<?php

namespace Tests\Feature;

use App\Actions\Knowledge\SearchKnowledge;
use App\Actions\Workspaces\CreateWorkspace;
use App\Jobs\VectorizeKnowledgePage;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use SqliteVector\Vector;
use Tests\TestCase;

class SqliteVectorKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    private string|false $previousBinary = false;

    protected function setUp(): void
    {
        $binary = getenv('SQLITE_VECTOR_TEST_BINARY');

        if (! is_string($binary) || $binary === '') {
            $this->markTestSkipped('Set SQLITE_VECTOR_TEST_BINARY to run the native SQLite vector integration tests.');
        }

        $this->previousBinary = getenv('SQLITE_VECTOR_BINARY');
        putenv("SQLITE_VECTOR_BINARY={$binary}");
        $_ENV['SQLITE_VECTOR_BINARY'] = $binary;
        $_SERVER['SQLITE_VECTOR_BINARY'] = $binary;

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->previousBinary === false) {
                putenv('SQLITE_VECTOR_BINARY');
            } else {
                putenv("SQLITE_VECTOR_BINARY={$this->previousBinary}");
            }

            unset($_ENV['SQLITE_VECTOR_BINARY'], $_SERVER['SQLITE_VECTOR_BINARY']);
        }
    }

    public function test_vectorization_job_stores_a_float32_blob(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
        ]);

        (new VectorizeKnowledgePage($page))->handle();

        $raw = DB::table('knowledge_pages')->where('id', $page->id)->first();
        $this->assertIsString($raw->embedding);
        $this->assertSame('blob', DB::selectOne('SELECT typeof(embedding) AS storage_type FROM knowledge_pages WHERE id = ?', [$page->id])->storage_type);
        $vector = Vector::f32ToArray($raw->embedding);
        $this->assertEqualsWithDelta(0.1, $vector[0], 0.000001);
        $this->assertEqualsWithDelta(0.2, $vector[1], 0.000001);
    }

    public function test_semantic_search_uses_the_native_scan_and_preserves_workspace_scope(): void
    {
        $this->configureEmbeddings([1.0, 0.0]);
        [$owner, $workspace] = $this->setupWorkspace();
        $stranger = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($stranger, ['name' => 'Other']);

        $billing = KnowledgePage::factory()->vectorized([0.99, 0.141])->create([
            'workspace_id' => $workspace->id,
            'title' => 'Billing',
        ]);
        KnowledgePage::factory()->vectorized([0.0, 1.0])->create([
            'workspace_id' => $workspace->id,
            'title' => 'Style',
        ]);
        $otherPage = KnowledgePage::factory()->vectorized([1.0, 0.0])->create([
            'workspace_id' => $otherWorkspace->id,
            'title' => 'Other workspace',
        ]);

        $results = SearchKnowledge::run($workspace, 'facturation');

        $this->assertSame('Billing', $results[0]['title']);
        $this->assertCount(2, $results);
        $this->assertNotContains($otherPage->id, array_column($results, 'id'));
        $this->assertSame('blob', DB::selectOne('SELECT typeof(embedding) AS storage_type FROM knowledge_pages WHERE id = ?', [$billing->id])->storage_type);

        $statement = DB::connection()->getPdo()->prepare(
            "SELECT rowid FROM vector_full_scan('knowledge_pages', 'embedding', ?)"
        );
        $statement->bindValue(1, Vector::f32([1.0, 0.0]), PDO::PARAM_LOB);
        $statement->execute();
        $this->assertNotEmpty($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function test_legacy_json_is_reembedded_before_entering_native_search(): void
    {
        $this->configureEmbeddings([1.0, 0.0]);
        [$owner, $workspace] = $this->setupWorkspace();
        $page = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'last_editor_id' => $owner->id,
            'title' => 'Facturation legacy',
            'body' => 'Ancien vecteur JSON.',
        ]);

        DB::table('knowledge_pages')->where('id', $page->id)->update([
            'embedding' => json_encode([0.99, 0.141], JSON_THROW_ON_ERROR),
            'embedded_at' => now(),
        ]);

        $fallback = (new SearchKnowledge)->search($workspace, 'facturation', null, 10, $owner);

        $this->assertSame(SearchKnowledge::MODE_LEXICAL, $fallback['mode']);
        $this->assertSame(SearchKnowledge::REASON_NO_VECTORIZED_PAGES, $fallback['reason']);
        $this->assertSame($page->id, $fallback['results'][0]['id']);

        (new VectorizeKnowledgePage($page->refresh()))->handle();

        $this->assertSame('blob', DB::selectOne('SELECT typeof(embedding) AS storage_type FROM knowledge_pages WHERE id = ?', [$page->id])->storage_type);
        $semantic = (new SearchKnowledge)->search($workspace, 'facturation', null, 10, $owner);
        $this->assertSame(SearchKnowledge::MODE_SEMANTIC, $semantic['mode']);
        $this->assertSame($page->id, $semantic['results'][0]['id']);
    }

    /**
     * @param  array<int, float>  $vector
     */
    private function configureEmbeddings(array $vector = [0.1, 0.2]): void
    {
        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);

        Http::fake(function (Request $request) use ($vector) {
            return Http::response(['data' => [['embedding' => $vector, 'index' => 0]]]);
        });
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
}
