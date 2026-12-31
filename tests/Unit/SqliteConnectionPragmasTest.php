<?php

namespace Tests\Unit;

use Tests\Concerns\InteractsWithEnvironmentVariables;
use Tests\Concerns\SqliteFileConnection;
use Tests\TestCase;

/**
 * What the engine actually holds once a file connection is open — the
 * settings the configuration promises, as SQLite reports them.
 */
class SqliteConnectionPragmasTest extends TestCase
{
    use InteractsWithEnvironmentVariables;
    use SqliteFileConnection;

    public function test_a_file_connection_applies_the_shipped_concurrency_settings(): void
    {
        $connection = $this->openSqliteFileConnection();

        $this->assertSame('wal', $this->sqlitePragma($connection, 'journal_mode'));
        $this->assertSame('5000', $this->sqlitePragma($connection, 'busy_timeout'));
        $this->assertSame('1', $this->sqlitePragma($connection, 'synchronous'), 'NORMAL is 1.');
        $this->assertSame('1', $this->sqlitePragma($connection, 'foreign_keys'));
    }

    public function test_environment_overrides_reach_the_engine(): void
    {
        $this->withEnvironmentVariables([
            'DB_JOURNAL_MODE' => 'DELETE',
            'DB_BUSY_TIMEOUT' => '1500',
            'DB_SYNCHRONOUS' => 'FULL',
        ], function (): void {
            $config = require config_path('database.php');

            $connection = $this->openSqliteFileConnection($config['connections']['sqlite']);

            $this->assertSame('delete', $this->sqlitePragma($connection, 'journal_mode'));
            $this->assertSame('1500', $this->sqlitePragma($connection, 'busy_timeout'));
            $this->assertSame('2', $this->sqlitePragma($connection, 'synchronous'), 'FULL is 2.');
        });
    }

    public function test_a_null_journal_mode_leaves_the_file_on_the_engine_default(): void
    {
        $this->withEnvironmentVariable('DB_JOURNAL_MODE', 'null', function (): void {
            $config = require config_path('database.php');

            $connection = $this->openSqliteFileConnection($config['connections']['sqlite']);

            $this->assertSame('delete', $this->sqlitePragma($connection, 'journal_mode'));
        });
    }

    public function test_the_wal_companions_live_next_to_the_database_file(): void
    {
        $connection = $this->openSqliteFileConnection();
        $connection->statement('create table t (id integer primary key, v text)');
        $connection->insert('insert into t (v) values (?)', ['row']);

        $file = $connection->getDatabaseName();

        $this->assertFileExists($file.'-wal');
        $this->assertFileExists($file.'-shm');
    }
}
