<?php

namespace App\Knowledge\Vectors;

use App\Models\KnowledgePage;
use Illuminate\Database\Eloquent\Builder;

/**
 * The knowledge base's vector search seam.
 *
 * Three implementations live behind this contract: pgvector on PostgreSQL
 * (the operator + ivfflat index, production), sqlite-vec on SQLite (the
 * vec0 virtual table, the autonomous single-container mode) and an exact
 * PHP cosine that works everywhere. KNOWLEDGE_VECTOR_DRIVER selects one,
 * "auto" resolves by database driver and by probing vec_version().
 *
 * On SQLite the knowledge_pages.embedding JSON column stays the source of
 * truth; the vec0 table is a secondary index kept in sync by upsert() so a
 * missing extension degrades to the PHP driver without re-embedding.
 */
interface VectorStore
{
    /**
     * Persist a page's embedding. Idempotent.
     *
     * @param  array<int, float>  $vector
     */
    public function upsert(KnowledgePage $page, array $vector): void;

    /**
     * Drop a page's embedding (the page itself stays untouched).
     */
    public function forget(KnowledgePage $page): void;

    /**
     * Rank the vectorized pages of the perimeter by decreasing cosine
     * similarity with $vector.
     *
     * $pages is the already-scoped Eloquent builder (workspace, project
     * perimeter, seesTransverse) built by SearchKnowledge::scopedPages().
     * $workspaceId lets the vec0 partition key bound the KNN before the
     * Eloquent scope trims what the partition cannot express.
     *
     * @param  Builder<KnowledgePage>  $pages
     * @param  array<int, float>  $vector
     * @return array<int, array{id: string, score: float}>
     */
    public function search(Builder $pages, array $vector, int $limit, string $workspaceId): array;
}
