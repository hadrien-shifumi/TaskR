<?php

namespace App\Knowledge\Vectors;

use App\Models\KnowledgePage;
use Illuminate\Database\Eloquent\Builder;

/**
 * The universal fallback: exact cosine computed in PHP over the JSON
 * embedding column. Works on every driver, needs no extension, and is
 * what the auto resolution lands on when vec0 cannot load. Brute force
 * like sqlite-vec, minus the C loop: fine for small instances.
 */
class PhpVectorStore implements VectorStore
{
    public function upsert(KnowledgePage $page, array $vector): void
    {
        VectorValidator::validate($vector);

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
        VectorValidator::validate($vector);

        return $pages
            ->whereNotNull('embedding')
            ->get()
            ->map(fn (KnowledgePage $page): array => [
                'id' => $page->id,
                'score' => $this->cosine($vector, $page->embedding ?? []),
            ])
            ->sortByDesc('score')
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Exact cosine similarity between two float vectors.
     *
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     */
    private function cosine(array $a, array $b): float
    {
        VectorValidator::validate($a);
        VectorValidator::validate($b, count($a));

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        $count = count($a);
        for ($i = 0; $i < $count; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
