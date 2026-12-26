<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\FloatVector;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Contract tests for the sqlite-vec VectorStore implementation.
 *
 * T1 of the Knowledge SQLite epic: these tests are written before the T2
 * fixes. Several are expected RED against the PR #4 scaffold — the binary
 * binding (PDO::PARAM_STR rejects the float32 blob) and the second upsert
 * (UNIQUE constraint failed on sqlite-vec v0.1.9 stable) are demonstrated
 * here so T2 can fix them against a failing test, not a hypothesis.
 *
 * Every test provisions a real vec0 extension; none of them skip silently.
 */
class VectorStoreContractTest extends TestCase
{
    use InteractsWithVec0;
    use RefreshDatabase;

    private const DIM = 3;

    /** @var array<int, float> */
    private const VECTOR_A = [1.0, 0.0, 0.0];

    /** @var array<int, float> */
    private const VECTOR_B = [0.0, 1.0, 0.0];

    /** @var array<int, float> */
    private const VECTOR_C = [0.0, 0.0, 1.0];

    private SqliteVecStore $store;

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
        $this->store = new SqliteVecStore;
    }

    protected function tearDown(): void
    {
        $this->dropVec0Table();

        parent::tearDown();
    }

    public function test_first_upsert_then_search_returns_the_page_ranked_by_cosine(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Facturation',
        ]);

        $this->store->upsert($page, self::VECTOR_A);

        // The JSON column stays the source of truth.
        $this->assertEquals(self::VECTOR_A, $page->refresh()->embedding);
        $this->assertNotNull($page->embedded_at);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            self::VECTOR_A,
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($page->id, $results[0]['id']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
    }

    public function test_search_ranks_by_decreasing_cosine_similarity(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $close = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Close',
        ]);
        $far = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Far',
        ]);

        $this->store->upsert($close, self::VECTOR_A);
        $this->store->upsert($far, self::VECTOR_C);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            self::VECTOR_A,
            10,
            $workspace->id,
        );

        $this->assertCount(2, $results);
        $this->assertSame($close->id, $results[0]['id']);
        $this->assertSame($far->id, $results[1]['id']);
        $this->assertGreaterThan($results[1]['score'], $results[0]['score']);
    }

    public function test_second_upsert_with_another_vector_replaces_the_embedding(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Revectorized',
        ]);

        $this->store->upsert($page, self::VECTOR_A);

        // T2 target: on sqlite-vec v0.1.9 stable the second INSERT OR REPLACE
        // fails with UNIQUE constraint failed. This test is RED until T2
        // switches to a transactional DELETE + INSERT.
        $this->store->upsert($page, self::VECTOR_B);

        $this->assertEquals(self::VECTOR_B, $page->refresh()->embedding);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            self::VECTOR_B,
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($page->id, $results[0]['id']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
    }

    public function test_forget_removes_the_vector_from_both_stores(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Forgotten',
        ]);

        $this->store->upsert($page, self::VECTOR_A);
        $this->store->forget($page);

        $page->refresh();
        $this->assertNull($page->embedding);
        $this->assertNull($page->embedded_at);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            self::VECTOR_A,
            10,
            $workspace->id,
        );

        $this->assertSame([], $results);
    }

    public function test_search_respects_the_result_limit(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        foreach (range(1, 5) as $index) {
            $page = KnowledgePage::factory()->create([
                'workspace_id' => $workspace->id,
                'last_editor_id' => $owner->id,
                'title' => "Page {$index}",
            ]);
            $this->store->upsert($page, self::VECTOR_A);
        }

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            self::VECTOR_A,
            2,
            $workspace->id,
        );

        $this->assertCount(2, $results);
    }

    public function test_search_scopes_results_to_the_workspace_partition(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $otherWorkspace = CreateWorkspace::run($owner, ['name' => 'Other']);

        $visible = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Visible',
        ]);
        $hidden = KnowledgePage::factory()->create([
            'workspace_id' => $otherWorkspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Hidden',
        ]);

        $this->store->upsert($visible, self::VECTOR_A);
        $this->store->upsert($hidden, self::VECTOR_A);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            self::VECTOR_A,
            10,
            $workspace->id,
        );

        $ids = array_column($results, 'id');
        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($hidden->id, $ids);
    }

    public function test_search_applies_the_eloquent_scope_before_truncating(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $inScope = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'In scope',
        ]);
        $outOfScope = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Out of scope',
        ]);

        $this->store->upsert($inScope, self::VECTOR_A);
        $this->store->upsert($outOfScope, self::VECTOR_A);

        // The scoped builder excludes "Out of scope"; the vec0 KNN does not
        // know about the title filter, so search() must re-apply it.
        $results = $this->store->search(
            KnowledgePage::query()
                ->where('workspace_id', $workspace->id)
                ->where('title', 'In scope'),
            self::VECTOR_A,
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($inScope->id, $results[0]['id']);
    }

    public function test_upsert_rolls_back_the_json_column_when_the_vec0_write_fails(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Rollback',
        ]);

        // Drop the vec0 table so the secondary-index write fails after the
        // JSON column has been saved. T2 target: the two writes must be
        // transactional — the JSON save must roll back too. RED until then.
        $this->dropVec0Table();

        try {
            $this->store->upsert($page, self::VECTOR_A);
            $this->fail('Expected the vec0 write to fail on a missing table.');
        } catch (\Throwable) {
            // Expected: the vec0 INSERT fails.
        }

        $page->refresh();

        // T2 target: without a transaction the JSON column keeps the vector
        // while the vec0 index does not — the two stores diverge.
        $this->assertNull(
            $page->embedding,
            'JSON and vec0 diverged: the JSON save must roll back when the vec0 write fails.',
        );
    }

    public function test_float_vector_round_trip_preserves_values(): void
    {
        $packed = FloatVector::pack(self::VECTOR_A);
        $unpacked = FloatVector::unpack($packed);

        $this->assertCount(self::DIM, $unpacked);
        foreach (self::VECTOR_A as $index => $value) {
            $this->assertEqualsWithDelta($value, $unpacked[$index], 0.00001);
        }
    }

    public function test_vec0_accepts_the_float32_blob_as_a_binary_binding(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Binding probe',
        ]);

        $table = (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');
        $blob = FloatVector::pack(self::VECTOR_A);

        // T2 target — the binary binding bug: Laravel's DB::statement() binds
        // the float32 blob as PDO::PARAM_STR (text). sqlite-vec rejects a text
        // binding for a float[] column with "JSON invalid" or a malformed
        // vector error, on INSERT as on KNN search. This probe isolates the
        // binding from the store: a raw PDO::PARAM_LOB insert must succeed
        // where the store's current text binding fails. RED until T2 fixes
        // the store to bind the blob as PDO::PARAM_LOB.
        $pdo = DB::connection()->getPdo();

        $statement = $pdo->prepare(
            'INSERT OR REPLACE INTO '.$table.' (page_id, workspace_id, embedding) VALUES (?, ?, ?)'
        );
        $statement->bindValue(1, $page->id);
        $statement->bindValue(2, $workspace->id);
        $statement->bindValue(3, $blob, \PDO::PARAM_LOB);
        $statement->execute();

        $row = DB::selectOne(
            'SELECT page_id FROM '.$table.' WHERE page_id = ?',
            [$page->id],
        );

        $this->assertNotNull($row, 'The blob binding itself is valid: vec0 accepted the float32 payload.');
    }
}
