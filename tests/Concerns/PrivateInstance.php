<?php

namespace Tests\Concerns;

use App\Enums\InstanceMode;

/**
 * Runs the test on a private instance (the shipped default), whatever the
 * suite's own mode (phpunit.xml runs it public so the legacy journeys keep
 * their behaviour).
 *
 * The mode is a config value read on every request: it is switched on the
 * test's application and restored right after the test — a config change
 * must never outlive its test (the container persists between the tests of
 * a ParaTest worker). Laravel calls the setUp/tearDown hooks below from the
 * trait name.
 */
trait PrivateInstance
{
    private ?string $instanceModeBeforeTest = null;

    protected function setUpPrivateInstance(): void
    {
        $this->instanceModeBeforeTest = config('taskr.instance_mode');

        config()->set('taskr.instance_mode', InstanceMode::Private->value);
    }

    protected function tearDownPrivateInstance(): void
    {
        if ($this->instanceModeBeforeTest !== null) {
            config()->set('taskr.instance_mode', $this->instanceModeBeforeTest);
            $this->instanceModeBeforeTest = null;
        }
    }
}
