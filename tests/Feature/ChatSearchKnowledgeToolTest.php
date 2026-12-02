<?php

namespace Tests\Feature;

use App\Actions\Workspaces\CreateWorkspace;
use App\Chat\Tools\SearchKnowledge;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatSearchKnowledgeToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        config()->set('knowledge.embeddings', [
            'base_url' => null,
            'api_key' => null,
            'model' => null,
            'dimensions' => 1024,
        ]);

        parent::tearDown();
    }

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    public function test_chatbot_search_knowledge_tool_returns_lexical_results_when_provider_fails(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Processus de règlement',
            'body' => 'Le règlement des factures clients.',
        ]);

        // The embeddings provider answers with a server error: the turn
        // must not break, the keyword fallback answers instead.
        Http::fake([
            'embeddings.test/v1/embeddings' => Http::response(['error' => ['message' => 'down']], 500),
        ]);

        $data = (new SearchKnowledge)->run(['query' => 'factures'], $workspace, $owner);

        $this->assertTrue($data['ok']);
        $this->assertSame('lexical', $data['result']['mode']);
        $this->assertSame('embeddings_unreachable', $data['result']['reason']);
        $this->assertSame('Processus de règlement', $data['result']['results'][0]['title']);
    }

    public function test_chatbot_search_knowledge_tool_works_without_embeddings_config(): void
    {
        config()->set('knowledge.embeddings', [
            'base_url' => null,
            'api_key' => null,
            'model' => null,
            'dimensions' => 1024,
        ]);

        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Runbooks de déploiement',
            'body' => 'Procédures de mise en production.',
        ]);

        $data = (new SearchKnowledge)->run(['query' => 'déploiement'], $workspace, $owner);

        $this->assertTrue($data['ok']);
        $this->assertSame('lexical', $data['result']['mode']);
        $this->assertSame('embeddings_not_configured', $data['result']['reason']);
        $this->assertSame('Runbooks de déploiement', $data['result']['results'][0]['title']);
    }

    public function test_chatbot_search_knowledge_tool_keeps_semantic_mode_when_embeddings_work(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $workspace->id,
            'title' => 'Processus de règlement',
            'body' => 'Le règlement des factures clients.',
        ]);

        Http::fake([
            'embeddings.test/v1/embeddings' => Http::response(['data' => [['embedding' => [1.0, 0.0]]]]),
        ]);

        $data = (new SearchKnowledge)->run(['query' => 'facturation'], $workspace, $owner);

        $this->assertTrue($data['ok']);
        $this->assertSame('semantic', $data['result']['mode']);
        $this->assertNull($data['result']['reason']);
        $this->assertSame('Processus de règlement', $data['result']['results'][0]['title']);
    }
}
