<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\PhpVectorStore;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contract tests for the PHP VectorStore — the reference implementation.
 *
 * The PHP driver needs no extension and defines the scoring semantics every
 * other driver must match (D5 of the Knowledge SQLite epic). These tests are
 * expected GREEN on the PR #4 scaffold: they pin the reference behaviour the
 * sqlite-vec tests and the T5 equivalence gate compare against.
 */
class PhpVectorStoreContractTest extends TestCase
{
    use RefreshDatabase;

    private PhpVectorStore $store;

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

        $this->store = new PhpVectorStore;
    }

    public function test_upsert_persists_the_json_column(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        $this->store->upsert($page, [1.0, 0.0, 0.0]);

        $page->refresh();
        // JSON round-trip normalises 0.0 to 0: compare loosely.
        $this->assertEquals([1.0, 0.0, 0.0], $page->embedding);
        $this->assertNotNull($page->embedded_at);
    }

    public function test_second_upsert_replaces_the_vector(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        $this->store->upsert($page, [1.0, 0.0, 0.0]);
        $this->store->upsert($page, [0.0, 1.0, 0.0]);

        $this->assertEquals([0.0, 1.0, 0.0], $page->refresh()->embedding);
    }

    public function test_forget_clears_the_json_column(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        $this->store->forget($page);

        $page->refresh();
        $this->assertNull($page->embedding);
        $this->assertNull($page->embedded_at);
    }

    public function test_search_ranks_by_decreasing_cosine_similarity(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $close = KnowledgePage::factory()->vectorized([0.99, 0.141])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Close',
        ]);
        $far = KnowledgePage::factory()->vectorized([0.0, 1.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Far',
        ]);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0],
            10,
            $workspace->id,
        );

        $this->assertCount(2, $results);
        $this->assertSame($close->id, $results[0]['id']);
        $this->assertSame($far->id, $results[1]['id']);
        $this->assertGreaterThan($results[1]['score'], $results[0]['score']);
    }

    public function test_search_ignores_pages_without_embedding(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Not vectorized',
            'embedding' => null,
            'embedded_at' => null,
        ]);
        $vectorized = KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Vectorized',
        ]);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0],
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($vectorized->id, $results[0]['id']);
    }

    public function test_search_respects_the_limit(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        foreach (range(1, 5) as $index) {
            KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
                'workspace_id' => $workspace->id,
                'last_editor_id' => $owner->id,
                'title' => "Page {$index}",
            ]);
        }

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0],
            3,
            $workspace->id,
        );

        $this->assertCount(3, $results);
    }

    public function test_search_returns_zero_score_for_null_vectors(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $nullPage = KnowledgePage::factory()->vectorized([0.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        $results = $this->store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0],
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($nullPage->id, $results[0]['id']);
        $this->assertSame(0.0, $results[0]['score']);
    }

    public function test_search_applies_the_eloquent_scope(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        $inScope = KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'In scope',
        ]);
        KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Out of scope',
        ]);

        $results = $this->store->search(
            KnowledgePage::query()
                ->where('workspace_id', $workspace->id)
                ->where('title', 'In scope'),
            [1.0, 0.0],
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($inScope->id, $results[0]['id']);
    }
}
