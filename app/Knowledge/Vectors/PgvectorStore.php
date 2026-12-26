<?php

namespace App\Knowledge\Vectors;

use App\Models\KnowledgePage;
use Illuminate\Database\Eloquent\Builder;

/**
 * pgvector on PostgreSQL: the embedding lives in knowledge_pages.embedding
 * (vector(N) + ivfflat cosine index), ranking happens in SQL.
 */
class PgvectorStore implements VectorStore
{
    public function upsert(KnowledgePage $page, array $vector): void
    {
        // The array cast serializes to JSON, which the vector column and
        // its <=> operator both accept.
        $page->forceFill([
            'embedding' => $vector,
            'embedded_at' => now(),
        ])->save();
    }

    public function forget(KnowledgePage $page): void
    {
        $page->forceFill([
            'embedding' => null,
            'embedded_at' => null,
        ])->save();
    }

    /**
     * @param  Builder<KnowledgePage>  $pages
     * @param  array<int, float>  $vector
     * @return array<int, array{id: string, score: float}>
     */
    public function search(Builder $pages, array $vector, int $limit, string $workspaceId): array
    {
        $encoded = json_encode($vector) ?: '[]';

        return $pages
            ->whereNotNull('embedding')
            ->selectRaw('knowledge_pages.id, 1 - (embedding <=> ?::vector) as similarity', [$encoded])
            ->orderByRaw('embedding <=> ?::vector', [$encoded])
            ->limit($limit)
            ->get()
            ->map(fn (KnowledgePage $row): array => [
                'id' => $row->id,
                'score' => (float) $row->similarity,
            ])
            ->all();
    }
}
