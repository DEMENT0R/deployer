<?php

namespace Tests\Unit;

use App\Services\Deploy\ProcessRunner;
use Tests\TestCase;

class ProcessRunnerTest extends TestCase
{
    public function test_panel_env_variables_do_not_leak_into_child_processes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'deployer-env-');
        file_put_contents($file, "DEPLOYER_TEST_LEAK=from-panel\n");

        putenv('DEPLOYER_TEST_LEAK=from-panel');
        $_SERVER['DEPLOYER_TEST_LEAK'] = 'from-panel';
        $_ENV['DEPLOYER_TEST_LEAK'] = 'from-panel';

        try {
            $runner = new class($file) extends ProcessRunner
            {
                public function __construct(private readonly string $file) {}

                protected function environmentFile(): string
                {
                    return $this->file;
                }
            };

            $result = $runner->run(
                [PHP_BINARY, '-r', 'echo getenv("DEPLOYER_TEST_LEAK") ?: "unset";'],
                base_path(),
            );

            $this->assertTrue($result->successful);
            $this->assertSame('unset', $result->output);
        } finally {
            putenv('DEPLOYER_TEST_LEAK');
            unset($_SERVER['DEPLOYER_TEST_LEAK'], $_ENV['DEPLOYER_TEST_LEAK']);
            @unlink($file);
        }
    }

    public function test_login_shell_environment_reaches_child_processes(): void
    {
        $keys = ['HOME', 'USER', 'LOGNAME', 'SHELL', 'LANG', 'LC_ALL'];
        $original = [];

        foreach ($keys as $key) {
            $original[$key] = getenv($key);
            putenv("{$key}=test-{$key}");
        }

        try {
            $result = (new ProcessRunner)->run(
                [PHP_BINARY, '-r', 'echo json_encode(array_map("getenv", '.var_export($keys, true).'));'],
                base_path(),
            );

            $this->assertTrue($result->successful);
            $this->assertSame(
                array_map(fn (string $key): string => "test-{$key}", $keys),
                json_decode($result->output, true),
            );
        } finally {
            foreach ($original as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");
            }
        }
    }
}
