<?php

namespace Tests\Unit;

use App\Enums\InstanceMode;
use Tests\TestCase;

/**
 * The instance mode (private | public) is a deployment setting. The suite
 * runs in public mode (phpunit.xml) so the legacy journeys keep their
 * behaviour: these tests pin the shipped default independently of that
 * variable, by evaluating the configuration file with the variable absent.
 */
class InstanceModeTest extends TestCase
{
    public function test_instance_mode_defaults_to_private_when_the_environment_variable_is_absent(): void
    {
        $this->withoutEnvironmentVariable('TASKR_INSTANCE_MODE', function (): void {
            $config = require config_path('taskr.php');

            $this->assertSame('private', $config['instance_mode']);
        });
    }

    public function test_the_configuration_reads_the_environment_variable(): void
    {
        $this->withEnvironmentVariable('TASKR_INSTANCE_MODE', 'public', function (): void {
            $config = require config_path('taskr.php');

            $this->assertSame('public', $config['instance_mode']);
        });
    }

    public function test_the_current_mode_follows_the_configuration(): void
    {
        config()->set('taskr.instance_mode', 'public');
        $this->assertSame(InstanceMode::Public, InstanceMode::current());
        $this->assertFalse(InstanceMode::current()->isPrivate());

        config()->set('taskr.instance_mode', 'private');
        $this->assertSame(InstanceMode::Private, InstanceMode::current());
        $this->assertTrue(InstanceMode::current()->isPrivate());
    }

    public function test_an_unknown_mode_value_closes_the_instance(): void
    {
        config()->set('taskr.instance_mode', 'open-to-everyone');

        $this->assertSame(InstanceMode::Private, InstanceMode::current());
    }

    public function test_a_missing_mode_value_closes_the_instance(): void
    {
        config()->set('taskr.instance_mode', null);

        $this->assertSame(InstanceMode::Private, InstanceMode::current());
    }

    /**
     * Runs the callback with the variable set to the given value in every
     * source the env() helper reads, then restores them exactly — a
     * ParaTest worker shares one process with the tests that follow.
     */
    private function withEnvironmentVariable(string $key, ?string $value, callable $callback): void
    {
        $env = $_ENV[$key] ?? null;
        $server = $_SERVER[$key] ?? null;
        $process = getenv($key);

        $this->setEnvironmentVariable($key, $value);

        try {
            $callback();
        } finally {
            $this->setEnvironmentVariable($key, null);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }

            if ($process !== false) {
                putenv("{$key}={$process}");
            }
        }
    }

    private function withoutEnvironmentVariable(string $key, callable $callback): void
    {
        $this->withEnvironmentVariable($key, null, $callback);
    }

    /**
     * Null removes the variable from every source.
     */
    private function setEnvironmentVariable(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            return;
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
