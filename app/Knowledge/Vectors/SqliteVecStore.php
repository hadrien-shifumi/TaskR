<?php

namespace App\Knowledge\Vectors;

use App\Models\KnowledgePage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * sqlite-vec on SQLite: a vec0 virtual table (page_id primary key,
 * workspace_id partition key, cosine distance) mirrors the JSON column.
 *
 * The vec0 KNN is bound to the workspace partition but ignores the project
 * perimeter, so search() oversamples (limit x oversample, capped) and lets
 * the scoped Eloquent builder trim before truncating to the real limit.
 *
 * Recall guard: when the candidate window is full, out-of-scope pages may
 * have crowded visible ones out of it. If the survivors cannot fill the
 * limit, search() falls back to the exact PHP cosine over the same
 * perimeter (logged) rather than losing pages silently. The fallback costs
 * a full PHP scan of the perimeter's vectorized pages — the price of
 * guaranteed recall; it only triggers on crowded windows, never on small
 * bases where the partition fits in the window.
 */
class SqliteVecStore implements VectorStore
{
    public function upsert(KnowledgePage $page, array $vector): void
    {
        VectorValidator::validate($vector, (int) config('knowledge.embeddings.dimensions', 1024));

        $encoded = json_encode($vector, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($page, $vector, $encoded): void {
            $page->forceFill([
                'embedding' => $vector,
                'embedded_at' => now(),
            ])->save();

            DB::statement('DELETE FROM '.$this->table().' WHERE page_id = ?', [$page->id]);
            DB::statement(
                'INSERT INTO '.$this->table().' (page_id, workspace_id, embedding) VALUES (?, ?, ?)',
                [$page->id, $page->workspace_id, $encoded],
            );
        });
    }

    public function forget(KnowledgePage $page): void
    {
        DB::transaction(function () use ($page): void {
            DB::statement('DELETE FROM '.$this->table().' WHERE page_id = ?', [$page->id]);

            $page->forceFill([
                'embedding' => null,
                'embedded_at' => null,
            ])->save();
        });
    }

    /**
     * @param  Builder<KnowledgePage>  $pages
     * @param  array<int, float>  $vector
     * @return array<int, array{id: string, score: float}>
     */
    public function search(Builder $pages, array $vector, int $limit, string $workspaceId): array
    {
        VectorValidator::validate($vector, (int) config('knowledge.embeddings.dimensions', 1024));

        $config = config('knowledge.vectors.sqlite_vec');
        $candidates = min($limit * (int) $config['oversample'], (int) $config['oversample_cap']);

        // distance_metric=cosine: distance = 1 - similarity.
        $rows = DB::select(
            'SELECT page_id, distance FROM '.$this->table()
            .' WHERE embedding MATCH ? AND workspace_id = ? AND k = ?',
            [json_encode($vector, JSON_THROW_ON_ERROR), $workspaceId, $candidates],
        );

        if ($rows === []) {
            return [];
        }

        $scores = collect($rows)->mapWithKeys(function ($row): array {
            $score = $row->distance === null ? 0.0 : 1.0 - (float) $row->distance;

            return [$row->page_id => is_finite($score) ? $score : 0.0];
        });

        // The caller's builder stays untouched: the fallback below needs the
        // pristine perimeter. whereNotNull keeps parity with the PHP driver
        // when a vec0 entry outlives its JSON embedding (a forget() not yet
        // wired, or a manual edit): the stale entry must not resurface.
        $results = (clone $pages)
            ->whereNotNull('embedding')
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

        // Recall guard. The KNN window is bound to the workspace partition
        // and ignores the project perimeter: when the window is full,
        // out-of-scope pages may have crowded visible ones out of it. If the
        // survivors cannot fill the limit, visible pages may be missing, so
        // the search falls back to the exact PHP cosine over the same
        // perimeter — never a silent recall loss. When the survivors fill
        // the limit, the returned pages are provably the closest visible
        // ones: any visible page outside a full window is farther than every
        // candidate, hence than the returned ones.
        if (count($rows) === $candidates && count($results) < $limit) {
            Log::info('sqlite-vec candidate window crowded by out-of-scope pages; falling back to the exact PHP cosine.', [
                'workspace_id' => $workspaceId,
                'candidates' => $candidates,
                'survivors' => count($results),
                'limit' => $limit,
            ]);

            return app(PhpVectorStore::class)->search(
                (clone $pages)->where('workspace_id', $workspaceId),
                $vector,
                $limit,
                $workspaceId,
            );
        }

        return $results;
    }

    private function table(): string
    {
        return (string) config('knowledge.vectors.sqlite_vec.table');
    }
}
