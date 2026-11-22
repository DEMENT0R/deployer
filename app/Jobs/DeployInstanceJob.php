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

    /** Как часто продлевать лок деплоя, когда деплой пишет вывод. */
    private const KEEP_ALIVE_SECONDS = 30.0;

    public function handle(InstanceDeployer $deployer): void
    {
        $deployment = Deployment::with('instance')->find($this->deploymentId);

        if (! $deployment || ! $deployment->instance) {
            return;
        }

        $instance = $deployment->instance;

        $lock = Cache::lock("deploy:instance:{$instance->id}", self::lockTtl());

        /*
         * Лок продлеваем, пока деплой подаёт признаки жизни: без этого его TTL истёк бы
         * посреди долгого молчаливого шага, и вторая джоба вошла бы в тот же каталог.
         * Продления троттлим — вывод приходит порциями построчно.
         */
        $lastKeepAlive = 0.0;
        $keepAlive = function () use ($lock, &$lastKeepAlive): void {
            if (microtime(true) - $lastKeepAlive < self::KEEP_ALIVE_SECONDS) {
                return;
            }

            $lastKeepAlive = microtime(true);
            $lock->extend(self::lockTtl());
        };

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

            $deployer->deploy($deployment, $keepAlive);
        } catch (Throwable $e) {
            report($e);
        } finally {
            $lock->release();
        }

        $this->notifyInitiator($deployment);
        $this->prune();
    }

    /**
     * TTL лока: больше самого долгого молчаливого шага (тихий шаг живёт не дольше своего
     * таймаута команды), плюс запас. Живой деплой между шагами продлевает лок сам.
     */
    private static function lockTtl(): int
    {
        return max(
            (int) config('deployer.default_timeout', 600),
            (int) config('deployer.test_timeout', 900),
        ) + 60;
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
