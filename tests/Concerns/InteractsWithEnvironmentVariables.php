<?php

namespace Tests\Concerns;

/**
 * Evaluates configuration files with a variable set, changed or absent.
 *
 * Deployment settings (database pragmas, instance mode…) are read through
 * env() when the configuration file is required, so the shipped default is
 * pinned by evaluating the file with the variable absent — and an override
 * is proven by evaluating it with the variable set. Every source the env()
 * helper reads is touched, then restored exactly: a ParaTest worker shares
 * one process with the tests that follow.
 */
trait InteractsWithEnvironmentVariables
{
    /**
     * Several variables at once — they are restored in reverse order.
     *
     * @param  array<string, string|null>  $variables
     */
    private function withEnvironmentVariables(array $variables, callable $callback): void
    {
        $key = array_key_first($variables);

        if ($key === null) {
            $callback();

            return;
        }

        $this->withEnvironmentVariable((string) $key, $variables[$key], function () use ($variables, $key, $callback): void {
            $this->withEnvironmentVariables(array_diff_key($variables, [$key => true]), $callback);
        });
    }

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
