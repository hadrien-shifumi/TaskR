<?php

namespace App\Knowledge\Vectors;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Resolves KNOWLEDGE_VECTOR_DRIVER (auto | pgvector | sqlite-vec | php)
 * into a VectorStore, failing loudly and early on an impossible explicit
 * choice, degrading silently on auto.
 */
class VectorStoreManager
{
    public const DRIVERS = ['auto', 'pgvector', 'sqlite-vec', 'php'];

    public function store(): VectorStore
    {
        $requested = (string) config('knowledge.vectors.driver', 'auto');
        $dbDriver = DB::connection()->getDriverName();

        $driver = $requested === 'auto' ? $this->autoDetect($dbDriver) : $requested;

        return match ($driver) {
            'pgvector' => $this->pgvector($dbDriver),
            'sqlite-vec' => $this->sqliteVec($dbDriver),
            'php' => app(PhpVectorStore::class),
            default => throw new InvalidArgumentException(
                "KNOWLEDGE_VECTOR_DRIVER '{$requested}' is invalid. Expected: ".implode(', ', self::DRIVERS).'.'
            ),
        };
    }

    private function autoDetect(string $dbDriver): string
    {
        if ($dbDriver === 'pgsql') {
            return 'pgvector';
        }

        return $this->sqliteVecAvailable() ? 'sqlite-vec' : 'php';
    }

    private function pgvector(string $dbDriver): VectorStore
    {
        if ($dbDriver !== 'pgsql') {
            throw new InvalidArgumentException(
                "The pgvector driver requires DB_CONNECTION=pgsql (current: {$dbDriver})."
            );
        }

        return app(PgvectorStore::class);
    }

    private function sqliteVec(string $dbDriver): VectorStore
    {
        if ($dbDriver !== 'sqlite') {
            throw new InvalidArgumentException(
                "The sqlite-vec driver requires DB_CONNECTION=sqlite (current: {$dbDriver})."
            );
        }

        if (! $this->sqliteVecAvailable()) {
            throw new InvalidArgumentException(
                "sqlite-vec was requested but the vec0 extension is not loadable. ".
                "Check SQLITE_VEC_EXTENSION, or set KNOWLEDGE_VECTOR_DRIVER=php."
            );
        }

        return app(SqliteVecStore::class);
    }

    /**
     * The vec0 capability probe: the provider loads the extension on every
     * fresh SQLite connection; only vec_version() tells whether it worked.
     */
    public function sqliteVecAvailable(): bool
    {
        try {
            DB::selectOne('SELECT vec_version()');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
