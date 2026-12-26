<?php

namespace Tests\Feature\Knowledge;

use App\Actions\Workspaces\CreateWorkspace;
use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\VectorStoreManager;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

class VectorStoreFallbackTest extends TestCase
{
    use InteractsWithVec0;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);
    }

    protected function tearDown(): void
    {
        $this->dropVec0Table();

        parent::tearDown();
    }

    public function test_auto_fallback_searches_existing_json_embeddings_and_logs_the_reason(): void
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $page = KnowledgePage::factory()->vectorized([1.0, 0.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        $this->dropVec0Table();
        config()->set('knowledge.vectors.driver', 'auto');
        $log = Log::spy();

        $store = (new VectorStoreManager)->store();

        $this->assertInstanceOf(PhpVectorStore::class, $store);

        $results = $store->search(
            KnowledgePage::query()->where('workspace_id', $workspace->id),
            [1.0, 0.0, 0.0],
            10,
            $workspace->id,
        );

        $this->assertCount(1, $results);
        $this->assertSame($page->id, $results[0]['id']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains(strtolower($message), 'falling back')
                && str_contains(strtolower($context['reason'] ?? ''), 'table'),
        );
    }
}
