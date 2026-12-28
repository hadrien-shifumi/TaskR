<?php

namespace Tests\Unit;

use App\Support\SqliteVectorSearch;
use PDO;
use Pdo\Sqlite as PdoSqlite;
use PDOStatement;
use SqliteVector\Vector;
use Tests\TestCase;

class SqliteVectorSearchTest extends TestCase
{
    public function test_rank_uses_an_exact_cosine_scan_with_filtered_ids_and_a_limit(): void
    {
        config()->set('sqlite-vector.extension_path', __FILE__);

        $pdo = $this->createMock(PdoSqlite::class);
        $statement = $this->createMock(PDOStatement::class);
        $sql = null;
        $bindings = [];

        $pdo->expects($this->once())
            ->method('loadExtension')
            ->with(__FILE__)
            ->willReturnCallback(static function (): void {});
        $pdo->expects($this->once())
            ->method('exec')
            ->with($this->stringContains('vector_init'))
            ->willReturn(0);
        $pdo->expects($this->once())
            ->method('prepare')
            ->willReturnCallback(function (string $query) use (&$sql, $statement): PDOStatement {
                $sql = $query;

                return $statement;
            });
        $statement->expects($this->exactly(4))
            ->method('bindValue')
            ->willReturnCallback(function (int|string $parameter, mixed $value, int $type = PDO::PARAM_STR) use (&$bindings): bool {
                $bindings[$parameter] = ['value' => $value, 'type' => $type];

                return true;
            });
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $statement->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([['id' => 'page-a', 'distance' => 0.25]]);

        $rows = (new SqliteVectorSearch($pdo))->rank([1.0, 0.0], ['page-a', 'page-b'], 5);

        $this->assertSame([['id' => 'page-a', 'distance' => 0.25]], $rows);
        $this->assertIsString($sql);
        $this->assertStringContainsString('vector_full_scan', $sql);
        $this->assertStringContainsString("'knowledge_pages'", $sql);
        $this->assertStringContainsString("'embedding'", $sql);
        $this->assertStringContainsString('IN (?,?)', $sql);
        $this->assertStringContainsString('ORDER BY scan.distance ASC', $sql);
        $this->assertSame(Vector::f32([1.0, 0.0]), $bindings[1]['value']);
        $this->assertSame(PDO::PARAM_LOB, $bindings[1]['type']);
        $this->assertSame('page-a', $bindings[2]['value']);
        $this->assertSame('page-b', $bindings[3]['value']);
        $this->assertSame(5, $bindings[4]['value']);
        $this->assertSame(PDO::PARAM_INT, $bindings[4]['type']);
    }

    public function test_rank_does_not_touch_the_database_without_candidate_pages(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->never())->method('exec');
        $pdo->expects($this->never())->method('prepare');

        $this->assertSame([], (new SqliteVectorSearch($pdo))->rank([1.0], [], 10));
    }
}
