<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\FloatVector;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Contract tests for the sqlite-vec VectorStore implementation.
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

    private function failAfterQuery(string $sqlFragment): void
    {
        $armed = true;

        DB::listen(function (QueryExecuted $query) use (&$armed, $sqlFragment): void {
            if (! $armed || ! str_contains(strtolower($query->sql), strtolower($sqlFragment))) {
                return;
            }

            $armed = false;

            throw new RuntimeException("Injected failure after {$sqlFragment}");
        });
    }

    private function assertInjectedFailure(Closure $callback, string $sqlFragment): void
    {
        try {
            $callback();
            $this->fail("Expected the injected failure after {$sqlFragment}.");
        } catch (RuntimeException $exception) {
            $this->assertSame("Injected failure after {$sqlFragment}", $exception->getMessage());
        }
    }

    /** @param  array<int, float>  $expected */
    private function assertStoredVector(KnowledgePage $page, Workspace $workspace, array $expected): void
    {
        $this->assertEquals($expected, $page->refresh()->embedding);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            $expected,
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($page->id, $results[0]['id']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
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

        $this->dropVec0Table();

        try {
            $this->store->upsert($page, self::VECTOR_A);
            $this->fail('Expected the vec0 write to fail on a missing table.');
        } catch (\Throwable) {
            // Expected: the vec0 INSERT fails.
        }

        $page->refresh();

        $this->assertNull(
            $page->embedding,
            'JSON and vec0 diverged: the JSON save must roll back when the vec0 write fails.',
        );
    }

    public function test_upsert_rolls_back_json_and_index_when_failure_follows_the_json_write(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);
        $this->store->upsert($page, self::VECTOR_A);

        $fragment = 'update "knowledge_pages"';
        $this->failAfterQuery($fragment);
        $this->assertInjectedFailure(
            fn () => $this->store->upsert($page, self::VECTOR_B),
            $fragment,
        );

        $this->assertStoredVector($page, $workspace, self::VECTOR_A);
    }

    public function test_upsert_rolls_back_when_failure_follows_the_index_write_and_retry_succeeds(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);
        $this->store->upsert($page, self::VECTOR_A);

        $fragment = 'into vec_knowledge_pages';
        $this->failAfterQuery($fragment);
        $this->assertInjectedFailure(
            fn () => $this->store->upsert($page, self::VECTOR_B),
            $fragment,
        );

        $this->assertStoredVector($page, $workspace, self::VECTOR_A);

        $this->store->upsert($page, self::VECTOR_B);

        $this->assertStoredVector($page, $workspace, self::VECTOR_B);
    }

    public function test_forget_rolls_back_json_and_index_when_failure_follows_the_index_delete(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);
        $this->store->upsert($page, self::VECTOR_A);

        $fragment = 'delete from vec_knowledge_pages';
        $this->failAfterQuery($fragment);
        $this->assertInjectedFailure(
            fn () => $this->store->forget($page),
            $fragment,
        );

        $this->assertStoredVector($page, $workspace, self::VECTOR_A);
    }

    public function test_forget_rolls_back_json_and_index_when_failure_follows_the_json_write(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);
        $this->store->upsert($page, self::VECTOR_A);

        $fragment = 'update "knowledge_pages"';
        $this->failAfterQuery($fragment);
        $this->assertInjectedFailure(
            fn () => $this->store->forget($page),
            $fragment,
        );

        $this->assertStoredVector($page, $workspace, self::VECTOR_A);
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
