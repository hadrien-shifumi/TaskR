<?php

use App\Support\SqliteDatabaseFile;
use Illuminate\Support\Facades\File;

/**
 * A throwaway directory playing the storage volume.
 */
function sqliteDatabaseDirectory(): string
{
    $directory = sys_get_temp_dir().'/taskr-sqlite-file-'.bin2hex(random_bytes(4));
    mkdir($directory, 0775, true);

    return $directory;
}

describe('sqlite database file', function () {
    test('a missing file is created empty, readable by its owner only', function () {
        $directory = sqliteDatabaseDirectory();

        try {
            $path = $directory.'/database.sqlite';
            SqliteDatabaseFile::prepare($path);

            expect(is_file($path))->toBeTrue()
                ->and(filesize($path))->toBe(0)
                ->and(fileperms($path) & 0777)->toBe(0640)
                ->and(dirname($path))->toBe($directory);
        } finally {
            File::deleteDirectory($directory);
        }
    });

    test('an existing file is left intact', function () {
        $directory = sqliteDatabaseDirectory();

        try {
            $path = $directory.'/database.sqlite';
            file_put_contents($path, 'SQLite format 3 — the data of a previous run');
            chmod($path, 0644);
            $inode = fileinode($path);

            SqliteDatabaseFile::prepare($path);

            // Not a byte, not a right, not an inode: it is the user's data.
            expect(file_get_contents($path))->toBe('SQLite format 3 — the data of a previous run')
                ->and(fileperms($path) & 0777)->toBe(0644)
                ->and(fileinode($path))->toBe($inode);
        } finally {
            File::deleteDirectory($directory);
        }
    });

    test('a missing directory is refused and never created', function () {
        // A typo in DB_DATABASE must not store the data on the container's
        // own layer, where the next image update loses it.
        $missing = sys_get_temp_dir().'/taskr-sqlite-missing-'.bin2hex(random_bytes(4));

        expect(fn () => SqliteDatabaseFile::prepare($missing.'/database.sqlite'))
            ->toThrow(RuntimeException::class, $missing)
            ->and(is_dir($missing))->toBeFalse();
    });

    test('a directory in place of the file is refused', function () {
        $directory = sqliteDatabaseDirectory();

        try {
            expect(fn () => SqliteDatabaseFile::prepare($directory))
                ->toThrow(RuntimeException::class, $directory)
                ->and(is_dir($directory))->toBeTrue();
        } finally {
            File::deleteDirectory($directory);
        }
    });

    test('preparing twice changes nothing', function () {
        $directory = sqliteDatabaseDirectory();

        try {
            $path = $directory.'/database.sqlite';
            SqliteDatabaseFile::prepare($path);
            $inode = fileinode($path);
            $modified = filemtime($path);

            clearstatcache();
            SqliteDatabaseFile::prepare($path);

            expect(fileinode($path))->toBe($inode)
                ->and(filemtime($path))->toBe($modified);
        } finally {
            File::deleteDirectory($directory);
        }
    });

    test('the file belongs to the account that owns the storage volume', function () {
        // The image's skeleton hands storage to www-data; the database
        // file follows. Only measurable where that account exists and the
        // process may hand files over (the image, as root).
        $account = posix_getpwnam('www-data');

        if ($account === false || posix_geteuid() !== 0) {
            $this->markTestSkipped('Needs the www-data account and root privileges, as in the image.');
        }

        $directory = sqliteDatabaseDirectory();

        try {
            $path = $directory.'/database.sqlite';
            SqliteDatabaseFile::prepare($path);

            expect(fileowner($path))->toBe($account['uid'])
                ->and(filegroup($path))->toBe(posix_getgrnam('www-data')['gid']);
        } finally {
            File::deleteDirectory($directory);
        }
    });
});
