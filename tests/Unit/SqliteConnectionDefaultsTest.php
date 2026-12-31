<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithEnvironmentVariables;
use Tests\TestCase;

/**
 * The SQLite connection carries a whole TaskR instance in single-container
 * deployments: several processes write the same file at once. These tests
 * pin the shipped concurrency settings and the default file location,
 * independently of the suite's own environment (phpunit.xml points the
 * suite at :memory:), by evaluating the configuration file with the
 * variables absent or set.
 */
class SqliteConnectionDefaultsTest extends TestCase
{
    use InteractsWithEnvironmentVariables;

    public function test_the_database_file_defaults_to_the_persistent_storage_directory(): void
    {
        $this->withoutEnvironmentVariable('DB_DATABASE', function (): void {
            $this->assertSame(storage_path('database.sqlite'), $this->shippedConnection()['database']);
        });
    }

    public function test_the_default_file_stays_out_of_the_code_directory_and_the_file_disks(): void
    {
        $this->withoutEnvironmentVariable('DB_DATABASE', function (): void {
            $file = $this->shippedConnection()['database'];

            $this->assertIsString($file);
            $this->assertFalse(str_starts_with($file, database_path()), 'The file must not live under the code directory.');

            foreach (['local', 'public'] as $disk) {
                $root = config("filesystems.disks.{$disk}.root");

                $this->assertIsString($root);
                $this->assertFalse(str_starts_with($file, $root), "The file must not live inside the {$disk} disk.");
            }
        });
    }

    public function test_journal_mode_defaults_to_wal(): void
    {
        $this->withoutEnvironmentVariable('DB_JOURNAL_MODE', function (): void {
            $this->assertSame('WAL', $this->shippedConnection()['journal_mode']);
        });
    }

    public function test_busy_timeout_defaults_to_five_seconds(): void
    {
        $this->withoutEnvironmentVariable('DB_BUSY_TIMEOUT', function (): void {
            $this->assertSame(5000, $this->shippedConnection()['busy_timeout']);
        });
    }

    public function test_synchronous_defaults_to_normal(): void
    {
        $this->withoutEnvironmentVariable('DB_SYNCHRONOUS', function (): void {
            $this->assertSame('NORMAL', $this->shippedConnection()['synchronous']);
        });
    }

    public function test_transactions_default_to_immediate(): void
    {
        $this->withoutEnvironmentVariable('DB_TRANSACTION_MODE', function (): void {
            $this->assertSame('IMMEDIATE', $this->shippedConnection()['transaction_mode']);
        });
    }

    #[DataProvider('environmentOverrides')]
    public function test_each_setting_is_overridable_from_the_environment(string $variable, string $value, string $setting, string $expected): void
    {
        $this->withEnvironmentVariable($variable, $value, function () use ($setting, $expected): void {
            // Compared as text: a value coming from the environment is a
            // string, and SQLite reads both the same way.
            $this->assertSame($expected, (string) $this->shippedConnection()[$setting]);
        });
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function environmentOverrides(): array
    {
        return [
            'journal mode' => ['DB_JOURNAL_MODE', 'DELETE', 'journal_mode', 'DELETE'],
            'busy timeout' => ['DB_BUSY_TIMEOUT', '1500', 'busy_timeout', '1500'],
            'synchronous' => ['DB_SYNCHRONOUS', 'FULL', 'synchronous', 'FULL'],
            'transaction mode' => ['DB_TRANSACTION_MODE', 'EXCLUSIVE', 'transaction_mode', 'EXCLUSIVE'],
        ];
    }

    #[DataProvider('nullableSettings')]
    public function test_a_null_value_disables_a_setting(string $variable, string $setting): void
    {
        $this->withEnvironmentVariable($variable, 'null', function () use ($setting): void {
            // Null keeps the engine's own behaviour: no PRAGMA is issued,
            // and the transaction mode falls back to the framework default.
            $this->assertNull($this->shippedConnection()[$setting]);
        });
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nullableSettings(): array
    {
        return [
            'journal mode' => ['DB_JOURNAL_MODE', 'journal_mode'],
            'busy timeout' => ['DB_BUSY_TIMEOUT', 'busy_timeout'],
            'synchronous' => ['DB_SYNCHRONOUS', 'synchronous'],
            'transaction mode' => ['DB_TRANSACTION_MODE', 'transaction_mode'],
        ];
    }

    /**
     * The SQLite connection as the configuration file ships it.
     *
     * @return array<string, mixed>
     */
    private function shippedConnection(): array
    {
        $config = require config_path('database.php');

        return $config['connections']['sqlite'];
    }
}
