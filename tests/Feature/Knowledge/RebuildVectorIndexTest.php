<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\VectorStoreManager;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Command tests for knowledge:rebuild-vector-index (epic T4).
 *
 * The vec0 table is a secondary index: the knowledge_pages.embedding JSON
 * column stays the source of truth. The command rebuilds the index from
 * that JSON without ever calling the embeddings provider, creates the
 * table when missing, purges orphaned entries, and handles dimension
 * changes through an explicit, transactional procedure.
 */
class RebuildVectorIndexTest extends TestCase
{
    use InteractsWithVec0;
    use RefreshDatabase;

    private const DIM = 3;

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

    /** @return array{0: User, 1: Workspace} */
    private function setupWorkspace(string $name = 'WS'): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => $name]);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    /** @param  array<int, float>|null  $embedding */
    private function createPage(Workspace $workspace, User $owner, ?array $embedding): KnowledgePage
    {
        return KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'embedding' => $embedding,
            'embedded_at' => $embedding === null ? null : now(),
        ]);
    }

    private function table(): string
    {
        return (string) config('knowledge.vectors.sqlite_vec.table', 'vec_knowledge_pages');
    }

    /** @return array<int, array{page_id: string, workspace_id: string, vector: string}> */
    private function vec0Entries(): array
    {
        return array_map(
            fn ($row): array => [
                'page_id' => (string) $row->page_id,
                'workspace_id' => (string) $row->workspace_id,
                'vector' => (string) $row->vector,
            ],
            DB::select(
                'SELECT page_id, workspace_id, vec_to_json(embedding) AS vector FROM '.$this->table().' ORDER BY page_id'
            ),
        );
    }

    /** @return array<int, string> */
    private function vec0PageIds(): array
    {
        return array_column($this->vec0Entries(), 'page_id');
    }

    private function vec0Dimension(): ?int
    {
        $row = DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$this->table()]);

        if ($row === null || preg_match('/\bembedding\s+float\s*\[\s*(\d+)\s*\]/i', (string) $row->sql, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private function insertVec0(string $pageId, string $workspaceId, string $vectorJson): void
    {
        DB::statement(
            'INSERT INTO '.$this->table().' (page_id, workspace_id, embedding) VALUES (?, ?, ?)',
            [$pageId, $workspaceId, $vectorJson],
        );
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

    /**
     * Run the command, converting an uncaught infrastructure failure into
     * the exit code a real console would return.
     *
     * @param  array<string, mixed>  $params
     */
    private function callRebuild(array $params = []): int
    {
        return $this->swallowInjectedFailure(
            fn (): int => Artisan::call('knowledge:rebuild-vector-index', $params),
        );
    }

    /**
     * The injected query failures propagate through Artisan::call at runtime;
     * the Closure parameter keeps that visible to static analysis too.
     */
    private function swallowInjectedFailure(Closure $callback): int
    {
        try {
            return $callback();
        } catch (RuntimeException) {
            return 1;
        }
    }

    public function test_rebuild_backfills_json_embeddings_without_any_provider_call(): void
    {
        Http::fake();

        [$owner, $workspace] = $this->setupWorkspace();
        $pageA = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);
        $pageB = $this->createPage($workspace, $owner, [0.0, 1.0, 0.0]);

        $this->assertSame([], $this->vec0Entries());

        $exit = Artisan::call('knowledge:rebuild-vector-index');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Backfilled: 2', $output);

        // D4 / acceptance: no embeddings provider call, no HTTP at all.
        Http::assertNothingSent();

        $this->assertEqualsCanonicalizing(
            [$pageA->id, $pageB->id],
            $this->vec0PageIds(),
        );

        // The rebuilt base is searchable again through the real manager.
        config()->set('knowledge.vectors.driver', 'sqlite-vec');
        $results = app(VectorStoreManager::class)->store()->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0, 0.0],
            10,
            $workspace->id,
        );

        $this->assertSame($pageA->id, $results[0]['id']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
    }

    public function test_rebuild_creates_the_vec0_table_when_missing(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);

        $this->dropVec0Table();
        $this->assertFalse($this->vec0TableExists());

        $exit = Artisan::call('knowledge:rebuild-vector-index');

        $this->assertSame(0, $exit, Artisan::output());
        $this->assertTrue($this->vec0TableExists());
        $this->assertSame(self::DIM, $this->vec0Dimension());
        $this->assertSame([$page->id], $this->vec0PageIds());
    }

    public function test_two_successive_rebuilds_produce_the_same_logical_index(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);
        $this->createPage($workspace, $owner, [0.0, 1.0, 0.0]);

        $this->assertSame(0, Artisan::call('knowledge:rebuild-vector-index'));
        $first = $this->vec0Entries();

        $this->assertSame(0, Artisan::call('knowledge:rebuild-vector-index'));
        $second = $this->vec0Entries();

        $this->assertSame($first, $second);
    }

    public function test_rebuild_purges_orphans_and_excludes_non_vectorized_pages(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $vectorized = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);
        $notVectorized = $this->createPage($workspace, $owner, null);

        // An entry whose page was hard-deleted, an entry whose page lost its
        // JSON embedding, and a valid entry.
        $this->insertVec0('hard-deleted-page', $workspace->id, '[0.0,0.0,1.0]');
        $this->insertVec0($notVectorized->id, $workspace->id, '[0.0,0.0,1.0]');
        $this->insertVec0($vectorized->id, $workspace->id, '[1.0,0.0,0.0]');

        $exit = Artisan::call('knowledge:rebuild-vector-index');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Purged: 2', $output);
        $this->assertSame([$vectorized->id], $this->vec0PageIds());
    }

    public function test_rebuild_keeps_soft_deleted_pages_holding_a_json_embedding(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);

        // Soft delete keeps the JSON embedding: the PHP driver still finds
        // the page after a restore, so the vec0 mirror must keep it too.
        $page->delete();

        $this->assertSame(0, Artisan::call('knowledge:rebuild-vector-index'));

        $this->assertContains($page->id, $this->vec0PageIds());
    }

    public function test_workspace_option_scopes_backfill_and_purge_to_the_partition(): void
    {
        [$ownerA, $workspaceA] = $this->setupWorkspace('A');
        [$ownerB, $workspaceB] = $this->setupWorkspace('B');

        $pageA = $this->createPage($workspaceA, $ownerA, [1.0, 0.0, 0.0]);
        $pageB = $this->createPage($workspaceB, $ownerB, [0.0, 1.0, 0.0]);

        // An orphan sitting in B's partition.
        $this->insertVec0('orphan-b', $workspaceB->id, '[0.0,0.0,1.0]');

        $exit = Artisan::call('knowledge:rebuild-vector-index', ['--workspace' => $workspaceA->id]);

        $this->assertSame(0, $exit, Artisan::output());
        $ids = $this->vec0PageIds();
        $this->assertContains($pageA->id, $ids);
        $this->assertNotContains($pageB->id, $ids, 'The other workspace must not be backfilled.');
        $this->assertContains('orphan-b', $ids, 'The other partition must not be purged.');

        $exit = Artisan::call('knowledge:rebuild-vector-index', ['--workspace' => $workspaceB->id]);

        $this->assertSame(0, $exit, Artisan::output());
        $ids = $this->vec0PageIds();
        $this->assertContains($pageB->id, $ids);
        $this->assertNotContains('orphan-b', $ids);
        $this->assertContains($pageA->id, $ids, 'The first workspace must stay intact.');
    }

    public function test_rebuild_refuses_a_dimension_mismatch_without_the_alter_flag(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);

        config()->set('knowledge.embeddings.dimensions', 4);

        $exit = $this->callRebuild();
        $output = Artisan::output();

        $this->assertSame(1, $exit, 'A dimension mismatch must fail loudly, never silently.');
        $this->assertStringContainsString('dimension', strtolower($output));

        // Nothing moved: the table and the JSON source of truth are intact.
        $this->assertSame(3, $this->vec0Dimension());
        $this->assertSame([], $this->vec0Entries());
        $this->assertEquals([1.0, 0.0, 0.0], $page->refresh()->embedding);
    }

    public function test_alter_dimensions_swaps_the_index_and_purges_incompatible_json(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $oldPage = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);
        $this->assertSame(0, Artisan::call('knowledge:rebuild-vector-index'));
        $this->assertCount(1, $this->vec0Entries());

        // The instance moves to a 2-dimensional model: one page was already
        // re-embedded at the new dimension, the other still carries the old one.
        config()->set('knowledge.embeddings.dimensions', 2);
        $newPage = $this->createPage($workspace, $owner, [0.5, 0.5]);

        $exit = Artisan::call('knowledge:rebuild-vector-index', ['--alter-dimensions' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertSame(2, $this->vec0Dimension());
        $this->assertStringContainsString('knowledge:reembed', $output);

        // The incompatible JSON embedding was purged, the compatible one kept.
        $this->assertNull($oldPage->refresh()->embedding);
        $this->assertNull($oldPage->embedded_at);
        $this->assertSame([0.5, 0.5], $newPage->refresh()->embedding);

        // The swapped index only holds the compatible page.
        $this->assertSame([$newPage->id], $this->vec0PageIds());
    }

    public function test_alter_dimensions_rolls_back_everything_on_failure(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);
        $this->assertSame(0, Artisan::call('knowledge:rebuild-vector-index'));

        config()->set('knowledge.embeddings.dimensions', 2);

        $this->failAfterQuery('create virtual table');

        $this->assertSame(1, $this->callRebuild(['--alter-dimensions' => true]));

        // The transaction restored the previous index and the JSON column.
        $this->assertSame(3, $this->vec0Dimension());
        $this->assertCount(1, $this->vec0Entries());
        $this->assertEquals([1.0, 0.0, 0.0], $page->refresh()->embedding);
    }

    public function test_rebuild_fails_actionably_without_the_extension(): void
    {
        // A file-backed SQLite connection on which vec0 was never loaded.
        // The default in-memory connection is left untouched: purging it
        // would break RefreshDatabase's transaction state for the next tests.
        $path = tempnam(sys_get_temp_dir(), 'taskr-rebuild-');
        $this->assertNotFalse($path);

        config()->set('knowledge.vectors.sqlite_vec.extension', '/nonexistent/vec0.so');
        config()->set('database.connections.no_vec0', [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        config()->set('database.default', 'no_vec0');

        try {
            $exit = $this->callRebuild();
            $output = strtolower(Artisan::output());

            $this->assertSame(1, $exit);
            $this->assertStringContainsString('extension', $output);
        } finally {
            config()->set('database.default', 'sqlite');
            DB::purge('no_vec0');
            unlink($path);
        }
    }

    public function test_rebuild_refuses_a_non_sqlite_database(): void
    {
        config()->set('database.default', 'pgsql');

        try {
            $exit = $this->callRebuild();
            $output = strtolower(Artisan::output());

            $this->assertSame(1, $exit);
            $this->assertStringContainsString('sqlite', $output);
        } finally {
            // Restore before teardown: RefreshDatabase rolls back the
            // connection named by the current default.
            config()->set('database.default', 'sqlite');
        }
    }

    public function test_rebuild_resumes_after_an_interruption(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $pages = [
            $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]),
            $this->createPage($workspace, $owner, [0.0, 1.0, 0.0]),
            $this->createPage($workspace, $owner, [0.0, 0.0, 1.0]),
        ];

        $this->failAfterQuery('insert into');

        $this->assertSame(1, $this->callRebuild());

        // Re-running completes the index: the per-page DELETE+INSERT backfill
        // is idempotent, so an interrupted run resumes where it stopped.
        $this->assertSame(0, Artisan::call('knowledge:rebuild-vector-index'));

        $ids = $this->vec0PageIds();
        foreach ($pages as $page) {
            $this->assertContains($page->id, $ids);
        }
    }

    public function test_alter_dimensions_cannot_be_combined_with_the_workspace_option(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $page = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);

        config()->set('knowledge.embeddings.dimensions', 2);

        $exit = $this->callRebuild([
            '--alter-dimensions' => true,
            '--workspace' => $workspace->id,
        ]);
        $output = strtolower(Artisan::output());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('workspace', $output);

        // The refusal is inert: the index and the JSON are untouched.
        $this->assertSame(3, $this->vec0Dimension());
        $this->assertEquals([1.0, 0.0, 0.0], $page->refresh()->embedding);
    }

    public function test_rebuild_reports_and_logs_rejected_vectors(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $good = $this->createPage($workspace, $owner, [1.0, 0.0, 0.0]);
        $corrupt = $this->createPage($workspace, $owner, [1.0, 0.0]);

        $log = Log::spy();

        $exit = Artisan::call('knowledge:rebuild-vector-index');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Rejected: 1', $output);

        $ids = $this->vec0PageIds();
        $this->assertContains($good->id, $ids);
        $this->assertNotContains($corrupt->id, $ids);

        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context = []): bool => ($context['page_id'] ?? null) === $corrupt->id
        );
    }
}
