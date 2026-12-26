<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\FloatVector;
use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Knowledge\Vectors\VectorStore;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Edge-case coverage for invalid vectors on the sqlite-vec and PHP drivers.
 *
 * Upstream references:
 * - https://github.com/asg017/sqlite-vec/issues/391 (null vectors)
 * - https://github.com/asg017/sqlite-vec/issues/259 (upsert)
 */
class VectorStoreEdgeCasesTest extends TestCase
{
    use InteractsWithVec0;
    use RefreshDatabase;

    private const DIM = 3;

    /** @return array{0: User, 1: Workspace} */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    /** @param  array<int, float>  $vector */
    private function assertInvalidUpsert(VectorStore $store, KnowledgePage $page, array $vector): void
    {
        try {
            $store->upsert($page, $vector);
            $this->fail('Expected the invalid vector to be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertNull($page->refresh()->embedding);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('knowledge.embeddings.dimensions', self::DIM);
        $this->provisionVec0(self::DIM);
    }

    protected function tearDown(): void
    {
        $this->dropVec0Table();

        parent::tearDown();
    }

    // ── FloatVector packing guards ────────────────────────────────────────

    public function test_pack_rejects_an_empty_vector(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('empty vector');

        FloatVector::pack([]);
    }

    public function test_pack_rejects_a_vector_with_nan(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FloatVector::pack([1.0, NAN, 3.0]);
    }

    public function test_pack_rejects_a_vector_with_infinity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FloatVector::pack([1.0, INF, 3.0]);
    }

    public function test_pack_rejects_a_vector_with_negative_infinity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FloatVector::pack([1.0, -INF, 3.0]);
    }

    public function test_stores_reject_empty_vectors_before_writing(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        foreach ([new PhpVectorStore, new SqliteVecStore] as $store) {
            $this->assertInvalidUpsert($store, $page, []);
        }
    }

    public function test_stores_reject_non_finite_vectors_before_writing(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        foreach ([NAN, INF, -INF] as $coordinate) {
            foreach ([new PhpVectorStore, new SqliteVecStore] as $store) {
                $this->assertInvalidUpsert($store, $page, [1.0, $coordinate, 3.0]);
            }
        }
    }

    public function test_stores_reject_empty_search_vectors(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        foreach ([new PhpVectorStore, new SqliteVecStore] as $store) {
            try {
                $store->search(
                    KnowledgePage::query()->where('workspace_id', $workspace->id),
                    [],
                    10,
                    $workspace->id,
                );
                $this->fail('Expected the empty search vector to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('empty', strtolower($exception->getMessage()));
            }
        }
    }

    // ── null vectors ──────────────────────────────────────────────────────

    public function test_sqlite_vec_and_php_stores_agree_on_null_vector_scores(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $nullPage = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Null vector',
        ]);
        $normalPage = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Normal vector',
        ]);

        $sqliteStore = new SqliteVecStore;
        $phpStore = new PhpVectorStore;

        $sqliteStore->upsert($nullPage, [0.0, 0.0, 0.0]);
        $sqliteStore->upsert($normalPage, [1.0, 0.0, 0.0]);
        $phpStore->upsert($nullPage, [0.0, 0.0, 0.0]);
        $phpStore->upsert($normalPage, [1.0, 0.0, 0.0]);

        $query = [1.0, 0.0, 0.0];
        $builder = fn () => KnowledgePage::query()->where('workspace_id', $workspace->id);

        $sqliteResults = collect($sqliteStore->search($builder(), $query, 10, $workspace->id))->keyBy('id');
        $phpResults = collect($phpStore->search($builder(), $query, 10, $workspace->id))->keyBy('id');

        $this->assertEqualsWithDelta(
            $phpResults->get($nullPage->id)['score'],
            $sqliteResults->get($nullPage->id)['score'],
            0.0001,
            'sqlite-vec and PHP drivers disagree on the null-vector score.',
        );
    }

    public function test_sqlite_vec_and_php_stores_agree_on_a_null_query_vector(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $nullPage = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);
        $normalPage = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        $sqliteStore = new SqliteVecStore;
        $phpStore = new PhpVectorStore;

        foreach ([$sqliteStore, $phpStore] as $store) {
            $store->upsert($nullPage, [0.0, 0.0, 0.0]);
            $store->upsert($normalPage, [1.0, 0.0, 0.0]);
        }

        $query = [0.0, 0.0, 0.0];
        $builder = fn () => KnowledgePage::query()->where('workspace_id', $workspace->id);
        $sqliteResults = collect($sqliteStore->search($builder(), $query, 10, $workspace->id))->keyBy('id');
        $phpResults = collect($phpStore->search($builder(), $query, 10, $workspace->id))->keyBy('id');

        $this->assertCount(2, $sqliteResults);
        $this->assertCount(2, $phpResults);
        foreach ([$nullPage->id, $normalPage->id] as $pageId) {
            $this->assertSame(0.0, $phpResults->get($pageId)['score']);
            $this->assertSame(0.0, $sqliteResults->get($pageId)['score']);
        }
    }

    // ── dimension mismatch ────────────────────────────────────────────────

    public function test_upsert_rejects_a_vector_whose_dimension_differs_from_the_table(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Wrong dimension',
        ]);

        $store = new SqliteVecStore;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/dimension/i');

        $store->upsert($page, [1.0, 0.0]);
    }

    public function test_sqlite_search_rejects_a_vector_whose_dimension_differs_from_the_table(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $store = new SqliteVecStore;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/dimension/i');

        $store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0],
            10,
            $workspace->id,
        );
    }

    public function test_php_search_rejects_a_dimension_mismatch_instead_of_truncating(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);
        $store = new PhpVectorStore;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/dimension/i');

        $store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0, 0.0],
            10,
            $workspace->id,
        );
    }
}
