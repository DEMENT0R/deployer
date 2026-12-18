<?php

namespace Tests\Unit;

use App\Exceptions\ScreenException;
use App\Models\Instance;
use App\Services\Deploy\PathValidator;
use App\Services\Deploy\ProcessResult;
use App\Services\Deploy\ProcessRunner;
use App\Services\ScreenMonitorService;
use App\Services\ScreenSessionService;
use Tests\TestCase;

class ScreenSessionServiceTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/deployer-screen-test';

        if (! is_dir($this->path)) {
            mkdir($this->path, 0777, true);
        }

        config([
            'deployer.allowed_path_prefixes' => [sys_get_temp_dir()],
            'deployer.serve_command' => 'php artisan serve --host=0.0.0.0 --port={port}',
            // Проверка «сессия жива» в тестах не должна ничего ждать.
            'deployer.screen_start_check_delay' => 0,
        ]);

        @unlink($this->logPath());
    }

    public function test_start_runs_serve_inside_a_detached_screen_in_the_instance_path(): void
    {
        $runner = $this->runner();
        $service = $this->service($runner, runningAfterStart: true);

        $session = $service->start($this->makeInstance());

        $this->assertSame('instance-1', $session);
        $this->assertSame([
            'screen', '-L', '-Logfile', $this->logPath(), '-dmS', 'instance-1',
            'bash', '-lc', 'php artisan serve --host=0.0.0.0 --port=8080',
        ], $runner->commands[0]);
        $this->assertSame(['screen', '-S', 'instance-1', '-X', 'log', 'off'], $runner->commands[1]);
        $this->assertSame(realpath($this->path), $runner->cwds[0]);
    }

    public function test_start_uses_the_instance_serve_command_when_set(): void
    {
        $runner = $this->runner();
        $service = $this->service($runner, runningAfterStart: true);

        $service->start($this->makeInstance(
            serveCommand: '~/local/php82/php artisan serve --host=0.0.0.0 --port={port}',
        ));

        $this->assertSame([
            'screen', '-L', '-Logfile', $this->logPath(), '-dmS', 'instance-1',
            'bash', '-lc', '~/local/php82/php artisan serve --host=0.0.0.0 --port=8080',
        ], $runner->commands[0]);
    }

    public function test_start_refuses_an_instance_without_a_session_name_or_port(): void
    {
        $service = $this->service($this->runner(), runningAfterStart: true);

        $this->expectException(ScreenException::class);
        $this->expectExceptionMessage('has no screen session name or serve port configured');

        $service->start($this->makeInstance(session: null, port: null));
    }

    public function test_start_refuses_a_session_that_is_already_running(): void
    {
        $service = $this->service($this->runner(), runningBeforeStart: true, runningAfterStart: true);

        $this->expectException(ScreenException::class);
        $this->expectExceptionMessage('is already running');

        $service->start($this->makeInstance());
    }

    public function test_start_fails_when_the_session_dies_right_after_launch(): void
    {
        // screen -dmS всегда выходит с нулём, поэтому упавший внутри serve виден
        // только по тому, что сессии нет.
        $service = $this->service($this->runner(), runningAfterStart: false);

        $this->expectException(ScreenException::class);
        $this->expectExceptionMessage('died right after start');

        $service->start($this->makeInstance());
    }

    public function test_start_includes_command_output_when_the_session_dies(): void
    {
        $runner = $this->runner();
        $service = $this->service($runner, runningAfterStart: false);
        file_put_contents($this->logPath(), "PHP Fatal error: custom failure\r\n");

        try {
            $service->start($this->makeInstance());
            $this->fail('Expected ScreenException.');
        } catch (ScreenException $exception) {
            $this->assertStringContainsString('died right after start', $exception->getMessage());
            $this->assertStringContainsString("Command output:\nPHP Fatal error: custom failure", $exception->getMessage());
        }

        $this->assertFileDoesNotExist($this->logPath());
    }

    public function test_start_reports_a_missing_instance_path(): void
    {
        $service = $this->service($this->runner(), runningAfterStart: true);

        $this->expectException(ScreenException::class);

        $service->start($this->makeInstance(path: sys_get_temp_dir().'/deployer-screen-missing'));
    }

    public function test_stop_quits_the_session_by_name(): void
    {
        $runner = $this->runner();

        $this->service($runner, runningAfterStart: false)->stop('alpha-test');

        $this->assertSame(['screen', '-S', 'alpha-test', '-X', 'quit'], $runner->commands[0]);
    }

    public function test_stop_surfaces_the_error_screen_printed(): void
    {
        $runner = $this->runner(successful: false, errorOutput: 'No screen session found.');

        $this->expectException(ScreenException::class);
        $this->expectExceptionMessage('No screen session found.');

        $this->service($runner, runningAfterStart: false)->stop('someone-elses');
    }

    public function test_restart_stops_and_starts_a_running_session(): void
    {
        $runner = $this->runner();

        // true: сессия сейчас работает, есть что перезапускать.
        // false: сразу после stop() проверка «уже запущена?» внутри start() — уже нет.
        // true: проверка «не умерла ли после запуска» внутри start() — жива.
        $service = $this->serviceWithExistsSequence($runner, [true, false, true]);

        $restarted = $service->restart($this->makeInstance());

        $this->assertTrue($restarted);
        $this->assertSame(['screen', '-S', 'instance-1', '-X', 'quit'], $runner->commands[0]);
        $this->assertSame([
            'screen', '-L', '-Logfile', $this->logPath(), '-dmS', 'instance-1',
            'bash', '-lc', 'php artisan serve --host=0.0.0.0 --port=8080',
        ], $runner->commands[1]);
    }

    public function test_restart_does_nothing_for_a_session_that_is_not_running(): void
    {
        $runner = $this->runner();

        $restarted = $this->serviceWithExistsSequence($runner, [false])
            ->restart($this->makeInstance());

        $this->assertFalse($restarted);
        $this->assertSame([], $runner->commands);
    }

    public function test_restart_does_nothing_for_an_instance_without_a_session_name_or_port(): void
    {
        $runner = $this->runner();

        $restarted = $this->serviceWithExistsSequence($runner, [true])
            ->restart($this->makeInstance(session: null, port: null));

        $this->assertFalse($restarted);
        $this->assertSame([], $runner->commands);
    }

    private function makeInstance(
        ?string $session = 'instance-1',
        ?int $port = 8080,
        ?string $path = null,
        ?string $serveCommand = null,
    ): Instance {
        return new Instance([
            'name' => 'MB 1',
            'path' => $path ?? $this->path,
            'screen_session' => $session,
            'serve_port' => $port,
            'serve_command' => $serveCommand,
        ]);
    }

    private function runner(bool $successful = true, string $errorOutput = ''): ProcessRunner
    {
        return new class($successful, $errorOutput) extends ProcessRunner
        {
            /** @var list<list<string>> */
            public array $commands = [];

            /** @var list<string> */
            public array $cwds = [];

            public function __construct(
                private readonly bool $successful,
                private readonly string $errorOutput,
            ) {}

            public function run(array $command, string $cwd, ?\Closure $onOutput = null, ?int $timeout = null): ProcessResult
            {
                $this->commands[] = $command;
                $this->cwds[] = $cwd;

                return new ProcessResult(
                    successful: $this->successful,
                    output: '',
                    errorOutput: $this->errorOutput,
                    exitCode: $this->successful ? 0 : 1,
                );
            }
        };
    }

    private function logPath(): string
    {
        return sys_get_temp_dir().'/deployer-screen-test.log';
    }

    private function service(
        ProcessRunner $runner,
        bool $runningBeforeStart = false,
        bool $runningAfterStart = false,
    ): ScreenSessionService {
        $monitor = new class($runner, $runningBeforeStart, $runningAfterStart) extends ScreenMonitorService
        {
            private int $calls = 0;

            public function __construct(
                ProcessRunner $runner,
                private readonly bool $before,
                private readonly bool $after,
            ) {
                parent::__construct($runner);
            }

            public function exists(string $name): bool
            {
                return $this->calls++ === 0 ? $this->before : $this->after;
            }
        };

        return new class($runner, new PathValidator, $monitor, $this->logPath()) extends ScreenSessionService
        {
            public function __construct(
                ProcessRunner $runner,
                PathValidator $pathValidator,
                ScreenMonitorService $monitor,
                private readonly string $logPath,
            ) {
                parent::__construct($runner, $pathValidator, $monitor);
            }

            protected function supported(): bool
            {
                return true;
            }

            protected function startupLogPath(): string|false
            {
                return $this->logPath;
            }
        };
    }

    /** @param  list<bool>  $sequence Ответы exists() по порядку вызовов, один за другим. */
    private function serviceWithExistsSequence(ProcessRunner $runner, array $sequence): ScreenSessionService
    {
        $monitor = new class($runner, $sequence) extends ScreenMonitorService
        {
            /** @param  list<bool>  $sequence */
            public function __construct(ProcessRunner $runner, private array $sequence)
            {
                parent::__construct($runner);
            }

            public function exists(string $name): bool
            {
                return array_shift($this->sequence) ?? false;
            }
        };

        return new class($runner, new PathValidator, $monitor, $this->logPath()) extends ScreenSessionService
        {
            public function __construct(
                ProcessRunner $runner,
                PathValidator $pathValidator,
                ScreenMonitorService $monitor,
                private readonly string $logPath,
            ) {
                parent::__construct($runner, $pathValidator, $monitor);
            }

            protected function supported(): bool
            {
                return true;
            }

            protected function startupLogPath(): string|false
            {
                return $this->logPath;
            }
        };
    }
}
