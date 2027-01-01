<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use SqliteVector\Client;
use SqliteVector\Extension;
use SqliteVector\Vector;

final class SqliteVectorSearch
{
    public function __construct(private readonly ?PDO $pdo = null) {}

    /**
     * @param  array<int, float>  $vector
     * @param  list<string>  $pageIds
     * @return list<array{id: string, distance: float}>
     */
    public function rank(array $vector, array $pageIds, int $limit): array
    {
        if ($pageIds === []) {
            return [];
        }

        if ($limit < 1) {
            throw new InvalidArgumentException('The vector search limit must be positive.');
        }

        $pdo = $this->pdo ?? DB::connection()->getPdo();

        // The image's preloaded mode: the module already registered the
        // engine on this connection, and the load below is what FrankenPHP's
        // worker threads refuse.
        if (! SqliteVectorMode::preloaded()) {
            $extensionPath = SqliteVectorMode::extensionPath();

            if ($extensionPath === null) {
                throw new RuntimeException('SQLite vector search requires the preloaded engine (SQLITE_VECTOR_PRELOADED) or a binary (SQLITE_VECTOR_BINARY).');
            }

            Extension::load($pdo, $extensionPath);
        }

        (new Client($pdo))->init('knowledge_pages', 'embedding', [
            'type' => 'FLOAT32',
            'dimension' => count($vector),
            'distance' => 'COSINE',
        ]);

        $placeholders = implode(',', array_fill(0, count($pageIds), '?'));
        $statement = $pdo->prepare(
            'SELECT knowledge_pages.id, scan.distance '
            ."FROM vector_full_scan('knowledge_pages', 'embedding', ?) AS scan "
            .'INNER JOIN knowledge_pages ON knowledge_pages.rowid = scan.rowid '
            ."WHERE knowledge_pages.id IN ({$placeholders}) "
            .'ORDER BY scan.distance ASC LIMIT ?'
        );

        if ($statement === false) {
            throw new RuntimeException('Failed to prepare the SQLite vector scan: '.implode(' ', $pdo->errorInfo()));
        }

        $statement->bindValue(1, Vector::f32($vector), PDO::PARAM_LOB);

        foreach ($pageIds as $index => $pageId) {
            $statement->bindValue($index + 2, $pageId, PDO::PARAM_STR);
        }

        $statement->bindValue(count($pageIds) + 2, $limit, PDO::PARAM_INT);

        if (! $statement->execute()) {
            throw new RuntimeException('Failed to execute the SQLite vector scan: '.implode(' ', $statement->errorInfo()));
        }

        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => [
            'id' => (string) $row['id'],
            'distance' => (float) $row['distance'],
        ], $rows);
    }
}
