<?php

namespace Tests\Support;

use Dotenv\Dotenv;
use PDO;
use PDOException;
use RuntimeException;

/**
 * The `composer test:pgsql` helper: the Unit and Feature suites against a
 * throwaway database on the PostgreSQL server of the .env.
 *
 * Tests default to SQLite, which checks neither varchar lengths nor the
 * dialect slips production would hit; this is the second driver. The
 * database is created before the run and dropped after it whatever the
 * outcome — the configured database is never connected to. A run killed
 * before its drop leaves its database behind: the next one sweeps it.
 */
final class PostgresTestDatabase
{
    /** Ownership mark of the databases this class creates and drops. */
    private const PREFIX = 'taskr_test_';

    /** The same ownership mark as a POSIX regex, as PostgreSQL reads it. */
    private const OWNED_PATTERN = '^taskr_test_[0-9a-f]{12}$';

    /** Extension the knowledge_pages migration needs, installed per database. */
    private const EXTENSION = 'vector';

    /**
     * Run the suites against a throwaway database and drop it afterwards.
     *
     * @param  list<string>  $arguments  Pest arguments: test files, `--filter`…
     */
    public function run(array $arguments, string $projectRoot): int
    {
        // A cached configuration ignores the environment: the tests would
        // read the real database from the cache.
        if (is_file($projectRoot.'/bootstrap/cache/config.php')) {
            throw new RuntimeException('a configuration cache exists (bootstrap/cache/config.php): run `php artisan config:clear` first.');
        }

        $settings = self::connectionSettings($projectRoot.'/.env', getenv());
        $database = self::name();

        $admin = $this->connect($settings, 'postgres');
        $this->sweepOrphans($admin);
        $admin->exec('CREATE DATABASE '.$database);

        try {
            $this->connect($settings, $database)->exec('CREATE EXTENSION IF NOT EXISTS '.self::EXTENSION);

            return $this->runPest($arguments, $projectRoot, $settings, $database);
        } finally {
            $admin->exec('DROP DATABASE IF EXISTS '.$database.' WITH (FORCE)');
        }
    }

    /**
     * Name of a database this run owns from its creation to its drop.
     */
    public static function name(): string
    {
        return self::PREFIX.bin2hex(random_bytes(6));
    }

    /**
     * Drop the sandboxes of runs killed before their own drop (Ctrl-C, a
     * timeout): same ownership mark, and nobody connected — a concurrent
     * run keeps its database (object in use).
     */
    private function sweepOrphans(PDO $admin): void
    {
        $orphans = $admin
            ->query("SELECT datname FROM pg_database WHERE datname ~ '".self::OWNED_PATTERN."'")
            ->fetchAll(PDO::FETCH_COLUMN);

        foreach ($orphans as $orphan) {
            try {
                $admin->exec('DROP DATABASE IF EXISTS "'.$orphan.'"');
            } catch (PDOException $e) {
                if ($e->getCode() !== '55006') {
                    throw $e;
                }
            }
        }
    }

    /**
     * Connection settings of the PostgreSQL server, read like the
     * application does: an exported variable first, then the .env file,
     * then the framework defaults.
     *
     * @param  array<string, string>  $exported
     * @return array{host: string, port: string, username: string, password: string}
     */
    public static function connectionSettings(string $envFile, array $exported): array
    {
        $contents = is_file($envFile) ? file_get_contents($envFile) : false;
        $parsed = is_string($contents) ? Dotenv::parse($contents) : [];

        $setting = fn (string $key, string $default = ''): string => $exported[$key] ?? $parsed[$key] ?? $default;

        return [
            'host' => $setting('DB_HOST', '127.0.0.1'),
            'port' => $setting('DB_PORT', '5432'),
            'username' => $setting('DB_USERNAME'),
            'password' => $setting('DB_PASSWORD'),
        ];
    }

    /**
     * Environment of the test process: the shell's, with the application
     * pointed at $database on the PostgreSQL server. DB_URL is emptied: a
     * URL exported in the shell would otherwise win over DB_DATABASE and
     * send `migrate:fresh` to a real database.
     *
     * @param  array<string, string>  $exported
     * @param  array{host: string, port: string, username: string, password: string}  $settings
     * @return array<string, string>
     */
    public static function environment(array $exported, array $settings, string $database): array
    {
        return [
            ...$exported,
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $settings['host'],
            'DB_PORT' => $settings['port'],
            'DB_USERNAME' => $settings['username'],
            'DB_PASSWORD' => $settings['password'],
            'DB_DATABASE' => $database,
            'DB_URL' => '',
        ];
    }

    /**
     * Through Pest, never plain PHPUnit: some test files are Pest-style
     * (`it(...)`), which PHPUnit's binary refuses. The Unit and Feature
     * suites run serially; test files given as arguments narrow them.
     *
     * @param  list<string>  $arguments
     * @param  array{host: string, port: string, username: string, password: string}  $settings
     */
    private function runPest(array $arguments, string $projectRoot, array $settings, string $database): int
    {
        $pipes = [];

        $process = proc_open(
            [PHP_BINARY, 'vendor/bin/pest', '--testsuite=Unit,Feature', ...$arguments],
            [1 => STDOUT, 2 => STDERR],
            $pipes,
            $projectRoot,
            self::environment(getenv(), $settings, $database),
        );

        if ($process === false) {
            throw new RuntimeException('could not start Pest.');
        }

        return proc_close($process);
    }

    /**
     * @param  array{host: string, port: string, username: string, password: string}  $settings
     */
    private function connect(array $settings, string $database): PDO
    {
        return new PDO(
            "pgsql:host={$settings['host']};port={$settings['port']};dbname={$database}",
            $settings['username'],
            $settings['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // An unreachable server fails fast instead of hanging.
                PDO::ATTR_TIMEOUT => 5,
            ],
        );
    }
}
