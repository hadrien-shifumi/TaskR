<?php

namespace App\Knowledge\Vectors;

use InvalidArgumentException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Rebuilds the vec0 secondary index from the knowledge_pages.embedding JSON
 * source of truth (epic T4, decision D4).
 *
 * Unlike knowledge:reembed — which recomputes every vector through the
 * embeddings provider — this rebuild only copies existing JSON vectors into
 * the vec0 table: no provider call, no HTTP. An existing SQLite base becomes
 * searchable again as-is.
 *
 * The backfill is a per-page DELETE+INSERT inside chunk transactions, so the
 * procedure is idempotent (two runs produce the same logical index) and
 * resumable (an interrupted run is completed by re-running the command).
 * Orphaned vec0 entries — hard-deleted pages or pages that lost their JSON
 * embedding — are purged; pages without an embedding stay excluded.
 *
 * A dimension mismatch between the table and KNOWLEDGE_EMBEDDINGS_DIMENSIONS
 * is refused loudly unless --alter-dimensions explicitly accepts the swap.
 */
class Vec0Rebuilder
{
    private const CHUNK = 100;

    public function rebuild(?string $workspaceId = null, bool $alterDimensions = false): Vec0RebuildResult
    {
        $this->guardSqliteDriver();
        $this->guardExtensionLoaded();

        $dimensions = (int) config('knowledge.embeddings.dimensions', 1024);
        $table = $this->table();
        $existing = $this->tableDimension($table);

        if ($existing !== null && $existing !== $dimensions) {
            if (! $alterDimensions) {
                throw new Vec0RebuildException($this->dimensionMismatchMessage($table, $existing, $dimensions));
            }

            return $this->alterDimensions($table, $existing, $dimensions);
        }

        $created = $existing === null;
        if ($created) {
            $this->createTable($table, $dimensions);
        }

        $backfill = $this->backfill($workspaceId, $table, $dimensions);
        $purged = $this->purgeOrphans($workspaceId, $table);

        return new Vec0RebuildResult(
            dimensions: $dimensions,
            tableCreated: $created,
            dimensionsChanged: false,
            previousDimensions: null,
            backfilled: $backfill['backfilled'],
            purgedOrphans: $purged,
            purgedIncompatibleJson: 0,
            rejected: $backfill['rejected'],
        );
    }

    /**
     * Dimension change procedure, parity with the documented pgvector one:
     * the index is swapped at the new dimension and the embeddings computed
     * at the old one are invalidated, then knowledge:reembed recomputes them
     * through the provider.
     *
     * vec0 v0.1.9 corrupts ALTER TABLE RENAME (its shadow tables do not
     * follow the rename), so the staging swap is the transactional
     * equivalent: drop and recreate inside one transaction. Any failure
     * rolls back to the previous index and the previous JSON columns.
     */
    private function alterDimensions(string $table, int $existing, int $dimensions): Vec0RebuildResult
    {
        $purgedJson = 0;
        $backfill = ['backfilled' => 0, 'rejected' => 0];

        DB::transaction(function () use ($table, $dimensions, &$purgedJson, &$backfill): void {
            DB::statement('DROP TABLE '.$table);
            $this->createTable($table, $dimensions);

            // json_array_length is NULL for malformed JSON: those rows are
            // incompatible too and must not survive silently.
            $purgedJson = DB::update(
                'UPDATE knowledge_pages SET embedding = NULL, embedded_at = NULL
                 WHERE embedding IS NOT NULL
                   AND (json_array_length(embedding) IS NULL OR json_array_length(embedding) != ?)',
                [$dimensions],
            );

            $backfill = $this->backfill(null, $table, $dimensions);
        });

        return new Vec0RebuildResult(
            dimensions: $dimensions,
            tableCreated: false,
            dimensionsChanged: true,
            previousDimensions: $existing,
            backfilled: $backfill['backfilled'],
            purgedOrphans: 0,
            purgedIncompatibleJson: $purgedJson,
            rejected: $backfill['rejected'],
        );
    }

    /**
     * Copy every stored JSON embedding into the vec0 table. Pages whose
     * vector is unusable (wrong dimension, malformed JSON) are skipped with
     * a logged warning and counted — never dropped silently.
     *
     * @return array{backfilled: int, rejected: int}
     */
    private function backfill(?string $workspaceId, string $table, int $dimensions): array
    {
        $backfilled = 0;
        $rejected = 0;

        DB::table('knowledge_pages')
            ->select(['id', 'workspace_id', 'embedding'])
            ->whereNotNull('embedding')
            ->when($workspaceId !== null, fn ($query) => $query->where('workspace_id', $workspaceId))
            ->chunkById(self::CHUNK, function ($pages) use ($table, $dimensions, &$backfilled, &$rejected): void {
                DB::transaction(function () use ($pages, $table, $dimensions, &$backfilled, &$rejected): void {
                    foreach ($pages as $page) {
                        $vector = json_decode((string) $page->embedding, true);

                        try {
                            VectorValidator::validate(is_array($vector) ? $vector : [], $dimensions);
                        } catch (InvalidArgumentException $exception) {
                            $rejected++;

                            Log::warning('knowledge:rebuild-vector-index skipped a page with an unusable embedding.', [
                                'page_id' => $page->id,
                                'reason' => $exception->getMessage(),
                            ]);

                            continue;
                        }

                        DB::statement('DELETE FROM '.$table.' WHERE page_id = ?', [$page->id]);
                        DB::statement(
                            'INSERT INTO '.$table.' (page_id, workspace_id, embedding) VALUES (?, ?, ?)',
                            [$page->id, $page->workspace_id, json_encode($vector, JSON_THROW_ON_ERROR)],
                        );

                        $backfilled++;
                    }
                });
            });

        return ['backfilled' => $backfilled, 'rejected' => $rejected];
    }

    /**
     * Drop vec0 entries whose page no longer holds a JSON embedding. With a
     * workspace option the purge stays inside that workspace's partition.
     */
    private function purgeOrphans(?string $workspaceId, string $table): int
    {
        if ($workspaceId !== null) {
            return DB::delete(
                'DELETE FROM '.$table.' WHERE workspace_id = ? AND page_id NOT IN (
                    SELECT id FROM knowledge_pages WHERE embedding IS NOT NULL AND workspace_id = ?
                )',
                [$workspaceId, $workspaceId],
            );
        }

        return DB::delete(
            'DELETE FROM '.$table.' WHERE page_id NOT IN (
                SELECT id FROM knowledge_pages WHERE embedding IS NOT NULL
            )'
        );
    }

    private function guardSqliteDriver(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'sqlite') {
            throw new Vec0RebuildException(
                "knowledge:rebuild-vector-index rebuilds the sqlite-vec (vec0) secondary index and requires a SQLite connection (current: {$driver}). "
                .'On PostgreSQL the pgvector index is the embedding column itself: follow the dimension change procedure of the installation guide instead.'
            );
        }
    }

    private function guardExtensionLoaded(): void
    {
        try {
            DB::selectOne('SELECT vec_version()');
        } catch (\Throwable) {
            throw new Vec0RebuildException(
                'The vec0 extension is not loadable on this connection. Set SQLITE_VEC_EXTENSION to the pinned sqlite-vec binary '
                .'(PHP >= 8.4 with Pdo\Sqlite::loadExtension()), or use KNOWLEDGE_VECTOR_DRIVER=php which needs no index.'
            );
        }
    }

    private function tableDimension(string $table): ?int
    {
        $row = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);

        if ($row === null) {
            return null;
        }

        if (preg_match('/\bembedding\s+float\s*\[\s*(\d+)\s*\]/i', (string) $row->sql, $matches) !== 1) {
            throw new Vec0RebuildException(
                "vec0 table '{$table}' has no readable embedding dimension. Drop it and re-run the command to recreate it."
            );
        }

        return (int) $matches[1];
    }

    private function createTable(string $table, int $dimensions): void
    {
        DB::statement(
            'CREATE VIRTUAL TABLE IF NOT EXISTS '.$table.' USING vec0(
                page_id text primary key,
                workspace_id text partition key,
                embedding float['.$dimensions.'] distance_metric=cosine
            )'
        );
    }

    private function dimensionMismatchMessage(string $table, int $existing, int $dimensions): string
    {
        return "vec0 table '{$table}' has dimension {$existing} but KNOWLEDGE_EMBEDDINGS_DIMENSIONS is {$dimensions}. "
            .'Refusing to rebuild silently. To change dimensions: '
            .'1) update KNOWLEDGE_EMBEDDINGS_DIMENSIONS in .env, '
            .'2) run php artisan knowledge:rebuild-vector-index --alter-dimensions to swap the index and purge the incompatible JSON embeddings, '
            .'3) run php artisan knowledge:reembed to recompute them through the provider.';
    }

    private function table(): string
    {
        return (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');
    }
}
