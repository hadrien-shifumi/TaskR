<?php

namespace App\Knowledge\Vectors;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Resolves KNOWLEDGE_VECTOR_DRIVER (auto | pgvector | sqlite-vec | php)
 * into a VectorStore, failing loudly and early on an impossible explicit
 * choice and logging the cause when auto degrades to PHP.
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

        $problem = $this->sqliteVecProblem();
        if ($problem === null) {
            return 'sqlite-vec';
        }

        Log::warning('sqlite-vec is unavailable; falling back to PHP vector search.', [
            'reason' => $problem,
        ]);

        return 'php';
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

        $problem = $this->sqliteVecProblem();
        if ($problem !== null) {
            throw new InvalidArgumentException(
                "sqlite-vec was requested but is unavailable: {$problem} ".
                'Check SQLITE_VEC_EXTENSION, KNOWLEDGE_EMBEDDINGS_DIMENSIONS and the vec0 table. '.
                'Run php artisan migrate to create a missing table after loading the extension, '.
                'or set KNOWLEDGE_VECTOR_DRIVER=php.'
            );
        }

        return app(SqliteVecStore::class);
    }

    public function sqliteVecAvailable(): bool
    {
        return $this->sqliteVecProblem() === null;
    }

    public function sqliteVecProblem(): ?string
    {
        try {
            if (DB::connection()->getDriverName() !== 'sqlite') {
                return 'sqlite-vec requires DB_CONNECTION=sqlite.';
            }

            DB::selectOne('SELECT vec_version()');
        } catch (\Throwable) {
            return 'vec0 extension is not loadable. Check SQLITE_VEC_EXTENSION and PHP >= 8.4 with Pdo\\Sqlite::loadExtension().';
        }

        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');

        try {
            $row = DB::selectOne(
                "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$table],
            );

            if ($row === null) {
                return "vec0 table '{$table}' is missing.";
            }

            $columns = DB::select('SELECT name FROM pragma_table_info(?)', [$table]);
        } catch (\Throwable) {
            return "vec0 table '{$table}' could not be inspected.";
        }

        $sql = (string) $row->sql;
        if (preg_match('/\bUSING\s+vec0\b/i', $sql) !== 1) {
            return "vec0 table '{$table}' is not a vec0 virtual table.";
        }

        $names = array_map(
            fn ($column): string => (string) $column->name,
            $columns,
        );
        foreach (['page_id', 'workspace_id', 'embedding'] as $required) {
            if (! in_array($required, $names, true)) {
                return "vec0 table '{$table}' is missing required column '{$required}'.";
            }
        }

        if (preg_match('/\bembedding\s+float\s*\[\s*(\d+)\s*\]/i', $sql, $matches) !== 1) {
            return "vec0 table '{$table}' has no readable embedding dimension.";
        }

        $actual = (int) $matches[1];
        $expected = (int) config('knowledge.embeddings.dimensions', 1024);
        if ($actual !== $expected) {
            return "vec0 table '{$table}' has dimension {$actual}; KNOWLEDGE_EMBEDDINGS_DIMENSIONS is {$expected}.";
        }

        return null;
    }
}
