<?php

namespace App\Services\Deploy;

use App\Enums\DeployAction;
use App\Enums\DeployStatus;
use App\Enums\DeployStep;
use App\Enums\Platform;
use App\Exceptions\DeployException;
use App\Models\Deployment;
use App\Models\Instance;
use App\Services\InstanceBackupService;
use Closure;
use Throwable;

class InstanceDeployer
{
    /**
     * Шаги, у которых пустая команда — штатное «нечего делать», а не отказ: шаг помечается
     * skipped, деплой идёт дальше. Кнопка такого шага отдельно блокируется в DeployController.
     *
     * @var list<DeployStep>
     */
    private const OPTIONAL_STEPS = [DeployStep::Backup, DeployStep::Composer, DeployStep::Cache, DeployStep::Test];

    public function __construct(
        private readonly PathValidator $pathValidator,
        private readonly GitService $gitService,
        private readonly ProcessRunner $processRunner,
        private readonly GitBranchResolver $branchResolver,
        private readonly FileCopyService $fileCopyService,
        private readonly InstanceBackupService $backups,
    ) {}

    public function deploy(Deployment $deployment, ?Closure $keepAlive = null): void
    {
        $instance = $deployment->instance;
        $action = $deployment->action;

        $steps = [];
        foreach ($action->steps() as $step) {
            $steps[$step->value] = 'pending';
        }
        $deployment->initializeSteps($steps);

        $onOutput = function (string $chunk) use ($deployment, $keepAlive): void {
            $deployment->appendOutput($chunk);

            if ($keepAlive) {
                $keepAlive();
            }
        };

        try {
            // Внутри try: непройденная валидация пути должна попасть в лог деплоя и уронить его
            // в failed. Снаружи она оставляла деплой навсегда в running с пустым логом, а причину —
            // только в laravel.log. Clone и Copy бутстрапят каталог, которого ещё нет, — путь
            // резолвим по-другому.
            $cwd = in_array($action, [DeployAction::Clone, DeployAction::Copy], true)
                ? $this->pathValidator->resolveForClone($instance)
                : $this->pathValidator->resolve($instance);

            foreach ($action->steps() as $step) {
                if ($keepAlive) {
                    $keepAlive();
                }

                if (in_array($step, self::OPTIONAL_STEPS, true) && blank($this->stepCommand($instance, $step))) {
                    $deployment->markStepSuccess($step);
                    $steps[$step->value] = 'skipped';
                    $deployment->update(['steps' => array_merge($deployment->steps ?? [], [$step->value => 'skipped'])]);

                    continue;
                }

                $this->step($deployment, $step, function () use ($step, $instance, $deployment, $cwd, $onOutput): void {
                    match ($step) {
                        DeployStep::Clone => $this->runClone($instance, $cwd, $onOutput),
                        DeployStep::Copy => $this->runCopy($deployment, $instance, $cwd, $onOutput),
                        DeployStep::Rollback => $this->runRollback($deployment, $cwd, $onOutput),
                        DeployStep::Backup => $this->runBackup($instance, $cwd, $onOutput),
                        DeployStep::Restore => $this->runRestore($instance, $deployment, $cwd, $onOutput),
                        DeployStep::Git => $this->runGit($instance, $deployment, $cwd, $onOutput),
                        DeployStep::Composer => $this->runComposer($instance, $cwd, $onOutput),
                        DeployStep::Cache => $this->runCache($instance, $cwd, $onOutput),
                        DeployStep::Migrate => $this->runMigrate($instance, $cwd, $onOutput),
                        DeployStep::Frontend => $this->runFrontend($instance, $cwd, $onOutput),
                        DeployStep::Test => $this->runTest($instance, $cwd, $onOutput),
                        DeployStep::Gc => $this->gitService->gc($cwd, $onOutput),
                    };
                });
            }

            $deployment->flushOutput();
            $deployment->update([
                'status' => DeployStatus::Success,
                'current_step' => null,
                'finished_at' => now(),
            ]);

            if (in_array($action, [DeployAction::Full, DeployAction::Branch, DeployAction::Rollback], true)) {
                $this->branchResolver->forget($instance);
            }
        } catch (Throwable $e) {
            $deployment->appendOutput("\n[ERROR] ".$e->getMessage());
            $deployment->flushOutput();
            $deployment->update([
                'status' => DeployStatus::Failed,
                'exit_code' => $deployment->exit_code ?? 1,
                'finished_at' => now(),
            ]);

            throw $e;
        }
    }

    private function step(Deployment $deployment, DeployStep $step, callable $callback): void
    {
        $deployment->markStepRunning($step);
        $deployment->appendOutput("\n--- {$step->value} ---\n");

        try {
            $callback();
            $deployment->flushOutput();
            $deployment->markStepSuccess($step);
        } catch (Throwable $e) {
            $deployment->flushOutput();
            $steps = $deployment->steps ?? [];
            $steps[$step->value] = 'failed';
            $deployment->update([
                'steps' => $steps,
                'exit_code' => 1,
            ]);

            throw $e;
        }
    }

    private function runClone(Instance $instance, string $target, Closure $onOutput): void
    {
        if (blank($instance->repository_url)) {
            throw new DeployException('Repository URL is not set for this instance.');
        }

        $this->gitService->cloneRepository(
            $instance->repository_url,
            $target,
            $instance->default_branch,
            $instance->git_remote,
            $onOutput,
        );
    }

    /**
     * Дубль файлов существующего инстанса в каталог нового. Источник резолвим через его
     * собственный инстанс — так путь проверяется теми же префиксами, что и при деплое на него.
     */
    private function runCopy(Deployment $deployment, Instance $instance, string $target, Closure $onOutput): void
    {
        if ($instance->platform === Platform::Windows) {
            throw new DeployException('Copying files is only supported on Linux instances.');
        }

        $source = $deployment->sourceInstance;

        if (! $source) {
            throw new DeployException('The source instance is no longer available.');
        }

        $sourcePath = $this->pathValidator->resolve($source);

        $onOutput("[deployer] Copying files from {$sourcePath}\n");

        $this->fileCopyService->copyTree($sourcePath, $target, $onOutput);
        $this->fileCopyService->seedEnv($sourcePath, $target, $onOutput);
    }

    private function runGit(Instance $instance, Deployment $deployment, string $cwd, Closure $onOutput): void
    {
        $branch = $deployment->branch ?? $instance->default_branch;

        if (! $branch) {
            throw new DeployException('Branch is required for git step.');
        }

        // Запоминаем HEAD до pull — это точка, к которой позволит вернуться будущий откат.
        $deployment->update(['commit_before' => $this->gitService->headCommit($cwd)['sha'] ?? null]);

        $this->gitService->deployBranch($cwd, $instance->git_remote, $branch, $onOutput);

        $deployment->update(['commit_after' => $this->gitService->headCommit($cwd)['sha'] ?? null]);
    }

    private function runRollback(Deployment $deployment, string $cwd, Closure $onOutput): void
    {
        // Целевой коммит контроллер кладёт в branch деплоя отката (см. DeployController::rollback).
        $target = $deployment->branch;

        if (blank($target)) {
            throw new DeployException('No rollback target commit.');
        }

        $deployment->update(['commit_before' => $this->gitService->headCommit($cwd)['sha'] ?? null]);

        $this->gitService->resetHard($cwd, $target, $onOutput);

        $deployment->update(['commit_after' => $this->gitService->headCommit($cwd)['sha'] ?? null]);
    }

    /**
     * Дамп БД целевого проекта. Саму команду в лог не пишем — в ней может стоять пароль от базы,
     * а лог деплоя видит любой тестировщик инстанса.
     */
    private function runBackup(Instance $instance, string $cwd, Closure $onOutput): void
    {
        $command = $instance->backup_command;

        if (blank($command)) {
            return;
        }

        $this->processRunner->runShellOrFail($command, $cwd, $onOutput);
    }

    /**
     * Накат дампа обратно в базу. Имя файла контроллер кладёт в branch деплоя (так же, как
     * коммит отката), но каталог мы всё равно перерешиваем сами: между постановкой в очередь
     * и запуском джобы дамп могли удалить, а имя из браузера — не путь.
     */
    private function runRestore(Instance $instance, Deployment $deployment, string $cwd, Closure $onOutput): void
    {
        $name = (string) $deployment->branch;
        $dump = $this->backups->resolve($instance, $name);

        if ($dump === null) {
            throw new DeployException("Dump is no longer available: {$name}");
        }

        // Страховочный дамп скрипт кладёт туда же, откуда взят этот: каталог у инстанса
        // может быть и не дефолтным, поэтому root и слаг передаём разобранными, а не из конфига.
        $directory = (string) $this->backups->directory($instance);

        $command = sprintf(
            'bash %s --file=%s --root=%s --slug=%s --keep=%d',
            escapeshellarg(base_path('scripts/restore-db.sh')),
            escapeshellarg($dump),
            escapeshellarg(dirname($directory)),
            escapeshellarg(basename($directory)),
            (int) config('deployer.backup_keep'),
        );

        $this->processRunner->runShellOrFail($command, $cwd, $onOutput);
    }

    private function runComposer(Instance $instance, string $cwd, Closure $onOutput): void
    {
        $command = $instance->composer_command;

        if (blank($command)) {
            return;
        }

        $this->processRunner->runShellOrFail($command, $cwd, $onOutput);
    }

    private function runCache(Instance $instance, string $cwd, Closure $onOutput): void
    {
        $command = $instance->cache_command;

        if (blank($command)) {
            return;
        }

        $this->processRunner->runShellOrFail($command, $cwd, $onOutput);
    }

    private function runMigrate(Instance $instance, string $cwd, Closure $onOutput): void
    {
        $this->processRunner->runShellOrFail($instance->migrate_command, $cwd, $onOutput);
    }

    private function runFrontend(Instance $instance, string $cwd, Closure $onOutput): void
    {
        $this->processRunner->runShellOrFail($instance->frontend_command, $cwd, $onOutput);
    }

    /**
     * Прогон тестов целевого проекта. Свой таймаут: сюит идёт дольше любого другого шага,
     * а общий DEPLOYER_TIMEOUT поднимать ради него — значит отпустить и composer с фронтом.
     */
    private function runTest(Instance $instance, string $cwd, Closure $onOutput): void
    {
        $command = $instance->test_command;

        if (blank($command)) {
            return;
        }

        $this->processRunner->runShellOrFail($command, $cwd, $onOutput, (int) config('deployer.test_timeout'));
    }

    /** Команда шага там, где шаг задаётся командой; у git/clone/copy/rollback своя логика. */
    private function stepCommand(Instance $instance, DeployStep $step): ?string
    {
        return match ($step) {
            DeployStep::Backup => $instance->backup_command,
            DeployStep::Composer => $instance->composer_command,
            DeployStep::Cache => $instance->cache_command,
            DeployStep::Migrate => $instance->migrate_command,
            DeployStep::Frontend => $instance->frontend_command,
            DeployStep::Test => $instance->test_command,
            default => null,
        };
    }
}
