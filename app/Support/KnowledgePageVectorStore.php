<?php

namespace App\Support;

use App\Models\KnowledgePage;
use PDO;
use RuntimeException;
use SqliteVector\Vector;

final class KnowledgePageVectorStore
{
    /**
     * @param  array<int, float>  $vector
     */
    public function store(KnowledgePage $page, array $vector): void
    {
        $embeddedAt = now();

        if (! SqliteVectorMode::enabled()) {
            $page->forceFill([
                'embedding' => $vector,
                'embedded_at' => $embeddedAt,
            ])->save();

            return;
        }

        $pdo = $page->getConnection()->getPdo();
        $statement = $pdo->prepare(
            'UPDATE knowledge_pages '
            .'SET embedding = :embedding, embedded_at = :embedded_at, updated_at = :updated_at '
            .'WHERE id = :id'
        );

        if ($statement === false) {
            throw new RuntimeException('Failed to prepare the SQLite vector write: '.implode(' ', $pdo->errorInfo()));
        }

        $timestamp = $page->fromDateTime($embeddedAt);
        $statement->bindValue(':embedding', Vector::f32($vector), PDO::PARAM_LOB);
        $statement->bindValue(':embedded_at', $timestamp, PDO::PARAM_STR);
        $statement->bindValue(':updated_at', $timestamp, PDO::PARAM_STR);
        $statement->bindValue(':id', $page->getKey(), PDO::PARAM_STR);

        if (! $statement->execute()) {
            throw new RuntimeException('Failed to write the SQLite vector: '.implode(' ', $statement->errorInfo()));
        }

        $page->refresh();
    }
}
