<?php

namespace Tests\Feature;

use App\Actions\Knowledge\SearchKnowledge;
use App\Actions\Knowledge\UpdateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\EmbeddingsNotConfigured;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SearchKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Query vector ~ "comment se passe la facturation d'un client":
     * close to the billing page vector, far from the style guide vector.
     */
    private const QUERY_VECTOR = [1.0, 0.0];

    private const BILLING_VECTOR = [0.99, 0.141];

    private const STYLE_VECTOR = [0.0, 1.0];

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

    private function configureEmbeddings(): void
    {
        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);

        Http::fake(function (Request $request) {
            return Http::response(['data' => [['embedding' => self::QUERY_VECTOR, 'index' => 0]]]);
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

    public function test_semantic_match_without_shared_keywords(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Processus de règlement et invoices',
            'body' => 'Le cycle de règlement des factures clients.',
        ]);
        KnowledgePage::factory()->vectorized(self::STYLE_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Guide de style des composants',
            'body' => 'Boutons, couleurs et espacements.',
        ]);

        $results = SearchKnowledge::run($workspace, 'comment se passe la facturation d\'un client');

        $this->assertNotEmpty($results);
        $this->assertSame('Processus de règlement et invoices', $results[0]['title']);
        $this->assertGreaterThan(0.98, $results[0]['score']);
        $this->assertSame('Guide de style des composants', $results[1]['title']);
        $this->assertLessThan(0.05, $results[1]['score']);
    }

    public function test_results_are_scoped_to_current_workspace(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        $stranger = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($stranger, ['name' => 'Other']);

        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $otherWorkspace->id,
            'title' => 'Their billing page',
            'body' => 'Not visible from our workspace.',
        ]);
        KnowledgePage::factory()->vectorized(self::STYLE_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Notre page',
            'body' => 'Seule page du workspace courant.',
        ]);

        $results = SearchKnowledge::run($workspace, 'facturation');

        $this->assertCount(1, $results);
        $this->assertSame('Notre page', $results[0]['title']);
    }

    public function test_results_expose_parent_chain(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        $root = KnowledgePage::factory()->vectorized(self::STYLE_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Racine',
            'body' => 'Corps racine.',
        ]);
        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Enfant',
            'body' => 'Corps enfant.',
            'parent_id' => $root->id,
        ]);

        $results = SearchKnowledge::run($workspace, 'facturation');

        $this->assertSame('Enfant', $results[0]['title']);
        $this->assertSame([['id' => $root->id, 'title' => 'Racine']], $results[0]['parentChain']);
    }

    public function test_project_filter_restricts_results(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        $billing = CreateProject::run($workspace, $owner, ['name' => 'Facturation']);
        $other = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'project_id' => $billing->id,
            'title' => 'Règlement',
            'body' => 'Factures.',
        ]);
        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'project_id' => $other->id,
            'title' => 'Hors périmètre',
            'body' => 'Autre projet.',
        ]);

        $results = SearchKnowledge::run($workspace, 'facturation', $billing->id);

        $this->assertCount(1, $results);
        $this->assertSame('Règlement', $results[0]['title']);
    }

    public function test_results_are_ranked_with_excerpt_and_score(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        $longBody = str_repeat('Le règlement des invoices clients passe par un cycle de validation complet. ', 20);

        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Long page',
            'body' => $longBody,
        ]);

        $results = SearchKnowledge::run($workspace, 'facturation', null, 5);

        $this->assertCount(1, $results);
        $this->assertSame($workspace->id, $workspace->id);
        $this->assertIsFloat($results[0]['score']);
        $this->assertLessThanOrEqual(282, mb_strlen($results[0]['excerpt']));
        $this->assertStringEndsWith('…', $results[0]['excerpt']);
        $this->assertStringNotContainsString("\n", $results[0]['excerpt']);
    }

    public function test_non_vectorized_pages_are_excluded_but_navigable(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        $pending = KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'En attente de vectorisation',
            'body' => 'Freshly edited, embedding pending.',
        ]);
        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Indexée',
            'body' => 'Already embedded.',
        ]);

        $results = SearchKnowledge::run($workspace, 'anything');

        $this->assertCount(1, $results);
        $this->assertSame('Indexée', $results[0]['title']);

        // Navigation ignores the vectorization state.
        $this->actingAs($owner)
            ->get("/knowledge/{$pending->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Knowledge/Index/index-page')
                ->where('selected.title', 'En attente de vectorisation'));
    }

    public function test_edited_page_reenters_search_with_new_content(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        $page = KnowledgePage::factory()->vectorized(self::STYLE_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Guide de style',
            'body' => 'Couleurs et espacements.',
        ]);

        // Not a match before the edit.
        $before = SearchKnowledge::run($workspace, 'facturation');
        $this->assertLessThan(0.05, $before[0]['score']);

        UpdateKnowledgePage::run($page, $owner, [
            'title' => 'Guide de style',
            'body' => 'Le règlement des invoices clients.',
        ]);

        // The sync-queue job re-embedded with the fake query vector: the
        // edited content now leads the search results.
        $after = SearchKnowledge::run($workspace, 'facturation');

        $this->assertSame($page->id, $after[0]['id']);
        $this->assertGreaterThan(0.99, $after[0]['score']);
    }

    public function test_unconfigured_embeddings_raise_explicit_error(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        config()->set('knowledge.embeddings', [
            'base_url' => null,
            'api_key' => null,
            'model' => null,
            'dimensions' => 1024,
        ]);

        $this->expectException(EmbeddingsNotConfigured::class);

        SearchKnowledge::run($workspace, 'facturation');
    }

    public function test_unconfigured_model_raises_explicit_error(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => null,
            'dimensions' => 2,
        ]);

        $this->expectException(EmbeddingsNotConfigured::class);

        SearchKnowledge::run($workspace, 'facturation');
    }

    public function test_unconfigured_embeddings_surface_a_state_message_in_the_ui(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();

        config()->set('knowledge.embeddings', [
            'base_url' => null,
            'api_key' => null,
            'model' => null,
            'dimensions' => 1024,
        ]);

        $this->actingAs($owner)
            ->get('/knowledge/search?q=facturation')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Knowledge/Index/index-page')
                ->where('searchUnavailable', true)
                ->where('query', 'facturation'));
    }

    public function test_search_mode_is_semantic_when_embeddings_work(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Processus de règlement et invoices',
            'body' => 'Le cycle de règlement des factures clients.',
        ]);

        $search = (new SearchKnowledge)->search($workspace, 'facturation', null, 10, $owner);

        $this->assertSame('semantic', $search['mode']);
        $this->assertNull($search['reason']);
        $this->assertSame('Processus de règlement et invoices', $search['results'][0]['title']);
    }

    public function test_search_knowledge_returns_lexical_results_when_no_page_is_vectorized(): void
    {
        $this->configureEmbeddings();
        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Guide de règlement des factures',
            'body' => 'Le cycle de règlement des clients.',
        ]);

        // The provider works, but no page carries an embedding yet: the
        // semantic pipeline has nothing to rank, the keyword fallback takes
        // over with an explicit cause.
        $search = (new SearchKnowledge)->search($workspace, 'factures', null, 10, $owner);

        $this->assertSame('lexical', $search['mode']);
        $this->assertSame('no_vectorized_pages', $search['reason']);
        $this->assertSame('Guide de règlement des factures', $search['results'][0]['title']);
        $this->assertIsFloat($search['results'][0]['score']);
    }

    public function test_lexical_fallback_respects_scope_and_project_filter(): void
    {
        // A dead provider forces the lexical mode for the whole test.
        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);
        Http::fake(function (Request $request) {
            return Http::response(['error' => ['message' => 'down']], 500);
        });

        [$owner, $workspace] = $this->setupWorkspace();

        $inScope = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
        $outOfScope = CreateProject::run($workspace, $owner, ['name' => 'Beta']);

        $guest = User::factory()->create();
        Membership::create([
            'user_id' => $guest->id,
            'workspace_id' => $workspace->id,
            'role' => 'guest',
        ]);
        ProjectMember::create([
            'project_id' => $inScope->id,
            'user_id' => $guest->id,
            'role' => 'member',
        ]);

        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'project_id' => $inScope->id,
            'title' => 'Page client',
            'body' => 'Contenu du perimetre.',
        ]);
        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'project_id' => $outOfScope->id,
            'title' => 'Page interne',
            'body' => 'Contenu interne.',
        ]);
        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'project_id' => null,
            'title' => 'Page transverse',
            'body' => 'Contenu transverse.',
        ]);

        // A guest sees only their perimeter's project pages: no transverse
        // page, no other project's page — the fallback never widens access.
        $search = (new SearchKnowledge)->search($workspace, 'contenu', null, 10, $guest);

        $this->assertSame('lexical', $search['mode']);
        $this->assertSame(['Page client'], array_column($search['results'], 'title'));

        // An explicit project_id outside the perimeter is a validation
        // refusal, never silently answered by the fallback.
        try {
            (new SearchKnowledge)->search($workspace, 'contenu', $outOfScope->id, 10, $guest);
            $this->fail('An out-of-perimeter project_id must be refused, even in lexical mode.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('project_id', $exception->errors());
        }
    }

    public function test_knowledge_ui_search_shows_lexical_results_when_semantic_is_unreachable(): void
    {
        // A dead provider: the web search degrades to keywords instead of
        // an empty "unavailable" state. Only the provider's URL is
        // intercepted: a global closure fake would also swallow Inertia's
        // server-side rendering request (it answers it with this 500
        // body, which breaks the page render) whenever a dev build or a
        // hot server is around.
        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);
        Http::fake([
            'https://embeddings.test/v1/*' => Http::response(['error' => ['message' => 'down']], 500),
        ]);

        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->vectorized(self::BILLING_VECTOR)->create([
            'workspace_id' => $workspace->id,
            'title' => 'Processus de règlement',
            'body' => 'Le règlement des factures clients.',
        ]);

        $this->actingAs($owner)
            ->get('/knowledge/search?q=factures')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Knowledge/Index/index-page')
                ->where('query', 'factures')
                ->where('searchMode', 'lexical')
                ->where('searchUnavailable', true)
                ->where('results.0.title', 'Processus de règlement'));
    }

    public function test_lexical_terms_skip_stop_words_and_keep_informative_compounds(): void
    {
        // A dead provider forces the lexical mode for the whole test.
        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);
        Http::fake(function (Request $request) {
            return Http::response(['error' => ['message' => 'down']], 500);
        });

        [$owner, $workspace] = $this->setupWorkspace();

        // The informative words of the agent's question live on page A.
        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Envoi des e-mails',
            'body' => 'Transport smtp, MailHog en staging.',
        ]);
        // Page B only carries stop words around the shared verb: the old
        // term selection (first five raw tokens) ranked it first.
        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Comment les commentaires sont-ils envoyés',
            'body' => 'Les mentions sont envoyés par notification.',
        ]);

        $search = (new SearchKnowledge)->search(
            $workspace,
            'comment les e-mails sont-ils envoyés, quel transport de mail, MailHog en staging',
            null,
            10,
            $owner,
        );

        $this->assertSame('lexical', $search['mode']);
        $this->assertSame(
            ['Envoi des e-mails', 'Comment les commentaires sont-ils envoyés'],
            array_column($search['results'], 'title'),
        );
    }

    public function test_lexical_terms_still_escape_like_wildcards_after_punctuation_trim(): void
    {
        // Regression guard for the term-selection rework: the LIKE
        // wildcards of a user query stay escaped after trimming.
        config()->set('knowledge.embeddings', [
            'base_url' => 'https://embeddings.test/v1',
            'api_key' => 'test-key',
            'model' => 'text-embedding-3-small',
            'dimensions' => 2,
        ]);
        Http::fake(function (Request $request) {
            return Http::response(['error' => ['message' => 'down']], 500);
        });

        [$owner, $workspace] = $this->setupWorkspace();

        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Taux à 50%_tva appliqué',
            'body' => 'Le taux réduit.',
        ]);
        // A near-miss the unescaped wildcards would match too: `%` matches
        // any run and `_` exactly one character.
        KnowledgePage::factory()->create([
            'workspace_id' => $workspace->id,
            'title' => 'Taux à 50x_tva appliqué',
            'body' => 'Le taux normal.',
        ]);

        $search = (new SearchKnowledge)->search($workspace, '50%_tva', null, 10, $owner);

        $this->assertSame(
            ['Taux à 50%_tva appliqué'],
            array_column($search['results'], 'title'),
        );
    }
}
