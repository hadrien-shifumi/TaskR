<?php

namespace Tests\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Opens real file SQLite connections configured exactly like the shipped
 * one — pragmas and transaction mode included — on throwaway files under
 * storage/framework/testing, and removes every trace of them afterwards
 * (Laravel calls the setUp/tearDown hooks below from the trait name). The
 * suite's default :memory: connection is never touched.
 */
trait SqliteFileConnection
{
    /** @var array<string, string>  Connection name => database file */
    private array $sqliteFiles = [];

    protected function setUpSqliteFileConnection(): void
    {
        $this->sqliteFiles = [];
    }

    protected function tearDownSqliteFileConnection(): void
    {
        $manager = $this->app->make(DatabaseManager::class);
        $connections = config('database.connections');

        foreach ($this->sqliteFiles as $name => $file) {
            $manager->purge($name);
            unset($connections[$name]);

            foreach ([$file, $file.'-wal', $file.'-shm', $file.'-journal'] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }

        config()->set('database.connections', $connections);

        $this->sqliteFiles = [];
    }

    /**
     * The connection a deployment gets: the shipped settings, optionally
     * overridden, always on a fresh file of its own.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function openSqliteFileConnection(array $overrides = []): Connection
    {
        $name = 'sqlite_file_'.Str::lower(Str::random(12));
        $file = storage_path('framework/testing')."/{$name}.sqlite";

        // The framework refuses to open a missing file instead of creating
        // it: the file is created here the way the entrypoint will.
        touch($file);

        config()->set("database.connections.{$name}", [
            ...config('database.connections.sqlite'),
            ...$overrides,
            'database' => $file,
        ]);

        $this->sqliteFiles[$name] = $file;

        return $this->app->make(DatabaseManager::class)->connection($name);
    }

    /**
     * A setting as SQLite holds it on the connection — the proof that the
     * configuration reached the engine, not only the configuration array.
     */
    private function sqlitePragma(Connection $connection, string $pragma): string
    {
        return $this->sqliteValue($connection, "pragma {$pragma}");
    }

    /**
     * The first column of the first row, as text — what PRAGMA reads and
     * scalar selects both answer.
     */
    private function sqliteValue(Connection $connection, string $sql): string
    {
        $value = $connection->getPdo()->query($sql)->fetchColumn();

        $this->assertNotFalse($value, "SQLite answered no row to: {$sql}");

        return (string) $value;
    }
}
