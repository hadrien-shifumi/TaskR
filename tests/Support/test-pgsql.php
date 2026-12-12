<?php

/**
 * `composer test:pgsql` entry point: the Unit and Feature suites against a
 * throwaway database on the PostgreSQL server of the .env. Arguments are
 * forwarded to Pest (test files, `--filter`…).
 */

use Tests\Support\PostgresTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$projectRoot = dirname(__DIR__, 2);

$arguments = $_SERVER['argv'] ?? [];

try {
    exit((new PostgresTestDatabase)->run(is_array($arguments) ? array_slice($arguments, 1) : [], $projectRoot));
} catch (Throwable $e) {
    fwrite(STDERR, 'test:pgsql aborted: '.$e->getMessage().PHP_EOL);
    exit(1);
}
