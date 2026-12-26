<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\FloatVector;
use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Edge-case fixtures for invalid vectors on the sqlite-vec driver.
 *
 * T1 of the Knowledge SQLite epic, preparation for T2: these tests pin the
 * expected behaviour for null vectors, NaN/Inf coordinates and dimension
 * mismatches so T2 can decide and implement the handling against a failing
 * (or characterisation) test rather than an ad-hoc choice.
 *
 * The PHP-driver reference behaviour for the same edge cases is pinned in
 * PhpVectorStoreContractTest (null vectors score 0.0, mismatched dimensions
 * compare over the shortest vector) — no extension needed there.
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
        // T2 decision to implement: NaN coordinates must be rejected at the
        // boundary, not silently packed into the blob. RED until T2.
        $this->expectException(InvalidArgumentException::class);

        FloatVector::pack([1.0, NAN, 3.0]);
    }

    public function test_pack_rejects_a_vector_with_infinity(): void
    {
        // T2 decision to implement: same guard for ±INF. RED until T2.
        $this->expectException(InvalidArgumentException::class);

        FloatVector::pack([1.0, INF, 3.0]);
    }

    public function test_pack_rejects_a_vector_with_negative_infinity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FloatVector::pack([1.0, -INF, 3.0]);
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

        // T2 decision to implement: sqlite-vec returns NULL/NaN distances for
        // null vectors (upstream issue #391) where the PHP driver returns 0.0.
        // The epic requires both drivers to agree. RED until T2 — currently
        // the sqlite-vec upsert itself fails on the binary binding bug.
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

        // The vec0 table is provisioned at DIM=3; a 2-dimensional vector must
        // be rejected explicitly, not truncated or padded silently.
        // RED until T2: the scaffold lets the SQL error escape unwrapped.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/dimension/i');

        $store->upsert($page, [1.0, 0.0]);
    }
}
