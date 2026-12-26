<?php

namespace Tests\Feature\Knowledge\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Shared provisioning for tests that exercise the sqlite-vec driver.
 *
 * The VectorStoreServiceProvider loads vec0 on every fresh SQLite connection
 * (ConnectionEstablished listener), so the extension is already available on
 * the Laravel connection — this trait verifies that and (re)creates the vec0
 * table at the dimension the test needs.
 *
 * The extension binary is resolved from SQLITE_VEC_EXTENSION (CI downloads
 * the pinned release and points the variable at it). When the binary is
 * missing or cannot be loaded, the test fails loudly — D1 of the Knowledge
 * SQLite epic: no sqlite-vec test may skip silently, CI must surface the
 * provisioning gap instead of greening over it.
 *
 * The migration creates the vec0 table at the configured embeddings dimension
 * (1024 by default). Tests use small vectors, so provisionVec0() drops and
 * recreates the table at the test's dimension — mirroring what T4's rebuild
 * command will do for dimension changes in production.
 */
trait InteractsWithVec0
{
    private function vec0ExtensionPath(): string
    {
        $path = config('knowledge.vectors.sqlite_vec.extension');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            $this->fail(
                'sqlite-vec extension not provisioned: set SQLITE_VEC_EXTENSION to the pinned vec0 binary. '
                .'CI downloads it in .github/workflows/tests.yml; locally, grab the v0.1.9 release from '
                .'https://github.com/asg017/sqlite-vec/releases and export SQLITE_VEC_EXTENSION=/path/to/vec0.so.'
            );
        }

        return $path;
    }

    /**
     * Verify vec0 is loaded on the current connection and (re)create the
     * virtual table at the given dimension. Returns the vec0 version string
     * as proof the extension is genuinely loaded (not merely present on disk).
     */
    private function provisionVec0(int $dimensions = 3): string
    {
        $this->vec0ExtensionPath();

        try {
            $version = (string) DB::selectOne('SELECT vec_version() as version')->version;
        } catch (\Throwable $exception) {
            $this->fail(
                'vec0 is not loaded on the Laravel SQLite connection. The VectorStoreServiceProvider loads it '
                .'from SQLITE_VEC_EXTENSION on ConnectionEstablished — check that the binary exists and that '
                .'this PHP runtime exposes Pdo\Sqlite::loadExtension(). '.$exception->getMessage()
            );
        }

        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');

        // The migration may have created the table at another dimension:
        // drop and recreate at the dimension this test needs.
        DB::statement('DROP TABLE IF EXISTS '.$table);

        DB::statement(
            'CREATE VIRTUAL TABLE '.$table.' USING vec0(
                page_id text primary key,
                workspace_id text partition key,
                embedding float['.$dimensions.'] distance_metric=cosine
            )'
        );

        return $version;
    }

    /**
     * Load vec0 on the current connection without creating the table — for
     * tests that need the extension present but the table absent.
     */
    private function loadVec0Extension(string $path): void
    {
        $pdo = DB::connection()->getPdo();

        if (! method_exists($pdo, 'loadExtension')) {
            $this->fail(
                'This PHP runtime exposes no loadExtension() on the PDO connection class '.get_class($pdo).'. '
                .'sqlite-vec requires a build where Pdo\Sqlite::loadExtension() is available (PHP >= 8.4 with '
                .'the sqlite driver registered, e.g. the official php:8.4 images or FrankenPHP) — see epic D6. '
                .'Extension binary: '.$path
            );
        }

        try {
            $pdo->loadExtension($path);
        } catch (\Throwable $exception) {
            // Already loaded by the provider on ConnectionEstablished: the
            // duplicate load is harmless, only surface genuine failures.
            try {
                DB::selectOne('SELECT vec_version()');
            } catch (\Throwable) {
                $this->fail("PDO::loadExtension({$path}) failed on ".get_class($pdo).": {$exception->getMessage()}");
            }
        }
    }

    private function dropVec0Table(): void
    {
        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');

        try {
            DB::statement('DROP TABLE IF EXISTS '.$table);
        } catch (\Throwable) {
            // The table may not exist (extension absent): nothing to drop.
        }
    }

    private function vec0TableExists(): bool
    {
        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');

        $row = DB::selectOne(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table],
        );

        return $row !== null;
    }
}
