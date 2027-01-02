<?php

namespace App\Support;

use RuntimeException;

/**
 * Probes the SQLite setup during installation: the pdo_sqlite driver, the
 * database file (created when absent, the way the entrypoint prepares it)
 * and its writability. Thin and stateless like DatabaseProber, so tests
 * can swap it for a fake.
 */
class SqliteProber
{
    /**
     * @return array{driver: bool, ok: bool, message: string}
     */
    public function probe(string $database): array
    {
        if (! extension_loaded('pdo_sqlite')) {
            return [
                'driver' => false,
                'ok' => false,
                'message' => 'The pdo_sqlite PHP extension is missing — enable it in php.ini (extension=pdo_sqlite) and re-run the installer.',
            ];
        }

        if (str_starts_with($database, ':')) {
            return ['driver' => true, 'ok' => true, 'message' => 'In-memory SQLite database.'];
        }

        try {
            SqliteDatabaseFile::prepare($database);
        } catch (RuntimeException $exception) {
            return ['driver' => true, 'ok' => false, 'message' => $exception->getMessage()];
        }

        $directory = dirname($database);

        if (! is_writable($directory)) {
            return ['driver' => true, 'ok' => false, 'message' => "The database directory is not writable: {$directory}"];
        }

        if (! is_writable($database)) {
            return ['driver' => true, 'ok' => false, 'message' => "The database file is not writable: {$database}"];
        }

        return ['driver' => true, 'ok' => true, 'message' => "SQLite database ready at {$database}"];
    }
}
