<?php

namespace App\Jobs;

use App\Enums\DeployStatus;
use App\Models\Deployment;
use App\Notifications\DeploymentFinished;
use App\Services\Deploy\InstanceDeployer;
use App\Services\DeploymentPruner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class DeployInstanceJob implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public function __construct(
        public int $deploymentId,
    ) {
        $this->timeout = config('deployer.job_timeout', 900);
    }

    public function handle(InstanceDeployer $deployer): void
    {
        $deployment = Deployment::with('instance')->find($this->deploymentId);

        if (! $deployment || ! $deployment->instance) {
            return;
        }

        $instance = $deployment->instance;

        $lock = Cache::lock("deploy:instance:{$instance->id}", self::lockTtl());

        if (! $lock->get()) {
            $deployment->update([
                'status' => DeployStatus::Failed,
                'output' => ($deployment->output ?? '')."\nAnother deployment is already running for this instance.",
                'finished_at' => now(),
            ]);

            return;
        }

        try {
            $deployment->update([
                'status' => DeployStatus::Running,
                'started_at' => now(),
            ]);

            $deployer->deploy($deployment);
        } catch (Throwable $e) {
            report($e);
        } finally {
            $lock->release();
        }

        $this->notifyInitiator($deployment);
        $this->prune();
    }

    /**
     * TTL лока больше job_timeout: очередь снимает воркер по job_timeout, а лок должен
     * пережить его с запасом. Продлевать лок нечем — у Cache::lock нет extend().
     */
    private static function lockTtl(): int
    {
        return (int) config('deployer.job_timeout', 900) + 60;
    }

    /**
     * Воркер умер посреди деплоя (таймаут очереди, kill): catch в InstanceDeployer уже
     * не сработает — помечаем деплой failed здесь, а не ждём stale_after. SIGKILL поймать
     * нечем, такой деплой всё равно останется running до stale_after.
     */
    public function failed(Throwable $e): void
    {
        $deployment = Deployment::find($this->deploymentId);

        if (! $deployment || ! in_array($deployment->status, [DeployStatus::Pending, DeployStatus::Running], true)) {
            return;
        }

        $deployment->update([
            'status' => DeployStatus::Failed,
            'exit_code' => $deployment->exit_code ?? 1,
            'finished_at' => now(),
            'output' => ($deployment->output ?? '')."\n[ERROR] Deploy job did not finish: {$e->getMessage()}",
        ]);

        try {
            $this->notifyInitiator($deployment);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Старые логи деплоев чистим здесь, а не по расписанию: на сервере панели может не быть
     * cron со schedule:run, а деплои идут постоянно. Один UPDATE — деплою это ничего не стоит.
     */
    private function prune(): void
    {
        try {
            app(DeploymentPruner::class)->prune();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Уведомление о завершении деплоя. Сбой отправки не должен ронять джобу — деплой уже прошёл.
     */
    private function notifyInitiator(Deployment $deployment): void
    {
        if (DeploymentFinished::enabledChannels() === []) {
            return;
        }

        $deployment->refresh()->loadMissing('user', 'instance');

        if (! $deployment->user || ! $deployment->instance) {
            return;
        }

        try {
            $deployment->user->notify(new DeploymentFinished($deployment));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
