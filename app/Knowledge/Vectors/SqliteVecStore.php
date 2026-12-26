<?php

namespace App\Knowledge\Vectors;

use App\Models\KnowledgePage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * sqlite-vec on SQLite: a vec0 virtual table (page_id primary key,
 * workspace_id partition key, cosine distance) mirrors the JSON column.
 *
 * The vec0 KNN is bound to the workspace partition but ignores the project
 * perimeter, so search() oversamples (limit x oversample, capped) and lets
 * the scoped Eloquent builder trim before truncating to the real limit.
 */
class SqliteVecStore implements VectorStore
{
    public function upsert(KnowledgePage $page, array $vector): void
    {
        // 1. Source of truth: the JSON column (array cast), same shape the
        // PHP driver and knowledge:reembed work with.
        $page->forceFill([
            'embedding' => $vector,
            'embedded_at' => now(),
        ])->save();

        // 2. Secondary index: the vec0 row, float32 blob.
        DB::statement(
            'INSERT OR REPLACE INTO '.$this->table().' (page_id, workspace_id, embedding) VALUES (?, ?, ?)',
            [$page->id, $page->workspace_id, FloatVector::pack($vector)],
        );
    }

    public function forget(KnowledgePage $page): void
    {
        DB::statement('DELETE FROM '.$this->table().' WHERE page_id = ?', [$page->id]);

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
        $config = config('knowledge.vectors.sqlite_vec');
        $candidates = min($limit * (int) $config['oversample'], (int) $config['oversample_cap']);

        // distance_metric=cosine: distance = 1 - similarity.
        $rows = DB::select(
            'SELECT page_id, distance FROM '.$this->table()
            .' WHERE embedding MATCH ? AND workspace_id = ? AND k = ?',
            [FloatVector::pack($vector), $workspaceId, $candidates],
        );

        if ($rows === []) {
            return [];
        }

        $scores = collect($rows)->mapWithKeys(
            fn ($row): array => [$row->page_id => 1.0 - (float) $row->distance],
        );

        return $pages
            ->whereIn('id', $scores->keys()->all())
            ->get(['id'])
            ->sortByDesc(fn (KnowledgePage $page): float => $scores->get($page->id, 0.0))
            ->take($limit)
            ->map(fn (KnowledgePage $page): array => [
                'id' => $page->id,
                'score' => $scores->get($page->id, 0.0),
            ])
            ->values()
            ->all();
    }

    private function table(): string
    {
        return (string) config('knowledge.vectors.sqlite_vec.table');
    }
}
