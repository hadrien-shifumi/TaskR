<?php

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use PDO;
use PDOException;
use Tests\Concerns\SqliteFileConnection;
use Tests\TestCase;

/**
 * Two writers on the same file, as in a deployment: the web server, the
 * queue worker and the scheduler all write while the others do. The second
 * writer is a separate process holding the write lock; the first one is a
 * connection configured exactly like the shipped one.
 *
 * The waiting writer runs the queue-pop pattern — read first, then write.
 * With deferred transactions, a writer that read before another one
 * committed fails on the write with "database is locked" at once, and no
 * busy timeout ever applies: only taking the write lock at the start of
 * the transaction turns that failure into a wait.
 */
class SqliteConcurrentWritersTest extends TestCase
{
    use SqliteFileConnection;

    /**
     * A separate PHP process: takes the write lock, says so, holds it for
     * LOCK_HOLD_MS (or until its stdin closes when 0), writes a row,
     * releases.
     */
    private const LOCK_HOLDER = <<<'PHP'
        $pdo = new PDO('sqlite:'.getenv('LOCK_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('BEGIN IMMEDIATE TRANSACTION');
        echo "LOCKED\n";
        flush();

        if ((int) getenv('LOCK_HOLD_MS') === 0) {
            fgets(fopen('php://stdin', 'r'));
        } else {
            usleep((int) getenv('LOCK_HOLD_MS') * 1000);
        }

        $pdo->exec("INSERT INTO t (v) VALUES ('holder')");
        $pdo->exec('COMMIT');
        echo "RELEASED\n";
        PHP;

    private const HOLD_MILLISECONDS = 600;

    /** @var array{process: resource, stdin: resource, stdout: resource, stderr: resource}|null */
    private ?array $lockHolder = null;

    protected function tearDown(): void
    {
        $this->releaseLockHolder();

        parent::tearDown();
    }

    public function test_a_writer_waits_for_a_concurrent_writer_instead_of_failing(): void
    {
        $connection = $this->openSqliteFileConnection();
        $connection->statement('create table t (id integer primary key, v text)');

        // Another process holds the write lock for a while, then commits a row of its own.
        $this->startLockHolder($connection->getDatabaseName(), self::HOLD_MILLISECONDS);

        $startedAt = hrtime(true);

        $connection->transaction(function (Connection $connection): void {
            $connection->selectOne('select count(*) from t');
            $connection->insert('insert into t (v) values (?)', ['waiter']);
        });

        $waitedMilliseconds = (hrtime(true) - $startedAt) / 1e6;

        $this->assertLockHolderReleased();
        $this->assertGreaterThanOrEqual(self::HOLD_MILLISECONDS / 2, $waitedMilliseconds, 'The writer did not wait for the lock holder.');
        $this->assertSame(['holder', 'waiter'], $this->sqliteColumn($connection, 'select v from t order by id'));
    }

    public function test_the_wait_is_bounded_by_the_busy_timeout(): void
    {
        $connection = $this->openSqliteFileConnection(['busy_timeout' => 200]);
        $connection->statement('create table t (id integer primary key, v text)');

        // This holder keeps the lock until the test releases it.
        $this->startLockHolder($connection->getDatabaseName(), 0);

        $startedAt = hrtime(true);

        try {
            $connection->transaction(function (Connection $connection): void {
                $connection->insert('insert into t (v) values (?)', ['impatient']);
            });
            $this->fail('The writer went through: the lock holder had not released.');
        } catch (PDOException $exception) {
            // A lock timeout on BEGIN surfaces as the raw PDO exception; on a
            // statement, as its QueryException subclass.
            $this->assertStringContainsString('database is locked', $exception->getMessage());
        }

        $waitedMilliseconds = (hrtime(true) - $startedAt) / 1e6;

        $this->assertGreaterThanOrEqual(150, $waitedMilliseconds, 'The writer did not wait for the busy timeout.');
        $this->assertLessThan(3000, $waitedMilliseconds, 'The writer waited far beyond the busy timeout.');
        $this->assertSame([], $this->sqliteColumn($connection, 'select v from t'));
    }

    public function test_a_missing_database_file_is_refused_instead_of_being_created(): void
    {
        // The entrypoint (not the framework) creates the file at boot: an
        // absent file must stop the start with a plain error rather than
        // silently serve an empty database.
        $file = storage_path('framework/testing').'/missing-'.uniqid().'.sqlite';

        config()->set('database.connections.sqlite_missing', [
            ...config('database.connections.sqlite'),
            'database' => $file,
        ]);

        $this->expectException(SQLiteDatabaseDoesNotExistException::class);

        try {
            // The connection opens lazily: the file is checked at the first use.
            $this->app->make('db')->connection('sqlite_missing')->getPdo();
        } finally {
            $this->assertFileDoesNotExist($file);
        }
    }

    private function startLockHolder(string $file, int $holdMilliseconds): void
    {
        $process = proc_open(
            [PHP_BINARY, '-r', self::LOCK_HOLDER],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            ['LOCK_DB' => $file, 'LOCK_HOLD_MS' => (string) $holdMilliseconds],
        );

        $this->assertIsResource($process, 'The lock holder process could not start.');

        [$stdin, $stdout, $stderr] = $pipes;

        $this->lockHolder = ['process' => $process, 'stdin' => $stdin, 'stdout' => $stdout, 'stderr' => $stderr];

        $line = fgets($stdout);

        if ($line === false) {
            $this->fail('The lock holder exited before taking the lock: '.stream_get_contents($stderr));
        }

        $this->assertSame('LOCKED', trim($line), 'The lock holder did not announce the lock.');
    }

    /**
     * Waits for the holder's commit — a failure there means it never
     * released the lock it announced.
     */
    private function assertLockHolderReleased(): void
    {
        $this->assertNotNull($this->lockHolder);

        $output = stream_get_contents($this->lockHolder['stdout']);

        $this->assertStringContainsString('RELEASED', (string) $output, 'The lock holder did not commit.');
    }

    private function releaseLockHolder(): void
    {
        if ($this->lockHolder === null) {
            return;
        }

        $holder = $this->lockHolder;
        $this->lockHolder = null;

        // Closing stdin releases a holder waiting for the signal; one on a
        // timer finishes on its own. The output is drained so the process
        // cannot block on a full pipe before exiting.
        fclose($holder['stdin']);
        stream_get_contents($holder['stdout']);
        fclose($holder['stdout']);
        fclose($holder['stderr']);

        proc_close($holder['process']);
    }

    /**
     * @return list<string>
     */
    private function sqliteColumn(Connection $connection, string $sql): array
    {
        return $connection->getPdo()->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
}
