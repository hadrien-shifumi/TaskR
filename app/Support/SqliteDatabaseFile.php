<?php

namespace App\Support;

use RuntimeException;

/**
 * The SQLite database file of the single-container deployment, prepared by
 * the entrypoint before the first command touches the database: created
 * when missing, never touched otherwise. The directory must already exist
 * — it is the mounted volume, and creating it here would silently store
 * the data on the container's own layer, lost at the next image update.
 */
final class SqliteDatabaseFile
{
    /**
     * The owner and group of the storage skeleton (docker/entrypoint.sh),
     * where the account exists and the process may hand files over.
     */
    public const string OWNER = 'www-data';

    public const string GROUP = 'www-data';

    /**
     * Readable and writable by the owner, readable by the group: SQLite
     * gives the -wal and -shm siblings the same rights as the file.
     */
    public const int MODE = 0640;

    public static function prepare(string $path): void
    {
        if (is_dir($path)) {
            throw new RuntimeException("the database path is a directory: {$path}");
        }

        $directory = dirname($path);

        if (! is_dir($directory)) {
            throw new RuntimeException("the database directory does not exist: {$directory}");
        }

        if (file_exists($path)) {
            return;
        }

        // 'x' creates and fails if the file appeared in the meantime: an
        // existing file is never truncated.
        $handle = @fopen($path, 'x');

        if ($handle === false) {
            throw new RuntimeException("unable to create the database file: {$path}");
        }

        fclose($handle);

        chmod($path, self::MODE);
        self::handOverTo($path);
    }

    private static function handOverTo(string $path): void
    {
        $owner = posix_getpwnam(self::OWNER);
        $group = posix_getgrnam(self::GROUP);

        if ($owner === false || $group === false || posix_geteuid() !== 0) {
            return;
        }

        chown($path, $owner['uid']);
        chgrp($path, $group['gid']);
    }
}
