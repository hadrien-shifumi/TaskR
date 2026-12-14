<?php

namespace Tests\Feature;

use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Knowledge\DeleteKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Membership;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class KnowledgeReferencesSearchTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_search_knowledge_references_matches_title_and_excludes_trashed_pages(): void
    {
        Queue::fake();
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);

        $guide = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Guide de style', 'body' => 'Corps.', 'project_id' => $project->id]);
        $underscored = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Rapport_final', 'body' => 'Corps.']);
        $lookalike = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Rapportafinal', 'body' => 'Corps.']);
        $root = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Racine', 'body' => 'Corps.', 'project_id' => $project->id]);
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Enfant', 'body' => 'Corps.', 'parent_id' => $root->id]);

        // A title match carries the project context and no hierarchy path.
        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'style']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $guide->id)
            ->assertJsonPath('0.title', 'Guide de style')
            ->assertJsonPath('0.projectId', $project->id)
            ->assertJsonPath('0.projectName', 'Alpha')
            ->assertJsonPath('0.path', []);

        // The search is case-insensitive.
        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'STYLE']))
            ->assertOk()
            ->assertJsonCount(1);

        // The child page shows its ancestor path as plain titles, root first.
        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'enfant']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.path', ['Racine']);

        // An underscore in the query matches literally, never as a wildcard.
        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'Rapport_final']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $underscored->id);

        // A trashed page leaves the results.
        DeleteKnowledgePage::run($guide, $owner);

        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'style']))
            ->assertOk()
            ->assertJsonCount(0);
    }

    public function test_search_knowledge_references_enforces_workspace_team_and_transverse_scope(): void
    {
        Queue::fake();
        [$owner, $workspace] = $this->setupWorkspace();

        $alpha = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
        $beta = CreateProject::run($workspace, $owner, ['name' => 'Beta']);

        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Transverse doc', 'body' => 'Corps.']);
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Guide alpha', 'body' => 'Corps.', 'project_id' => $alpha->id]);
        CreateKnowledgePage::run($workspace, $owner, ['title' => 'Guide beta', 'body' => 'Corps.', 'project_id' => $beta->id]);

        // Another workspace with its own page: never visible from here.
        $otherOwner = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($otherOwner, ['name' => 'Other WS']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $otherProject = CreateProject::run($otherWorkspace, $otherOwner, ['name' => 'Other project']);
        CreateKnowledgePage::run($otherWorkspace, $otherOwner, ['title' => 'Autre espace', 'body' => 'Corps.', 'project_id' => $otherProject->id]);

        app(WorkspaceContext::class)->set($workspace);
        $this->withSession(['workspace_id' => $workspace->id]);

        // The workspace owner sees every page of their workspace, and only theirs.
        $response = $this->actingAs($owner)
            ->getJson(route('knowledge.references'))
            ->assertOk()
            ->assertJsonCount(3);

        $titles = collect(asArray($response->json()))->pluck('title')->sort()->values()->all();
        $this->assertSame(['Guide alpha', 'Guide beta', 'Transverse doc'], $titles);

        // A member without a team row sees only the transverse pages.
        $member = User::factory()->create();
        Membership::create([
            'user_id' => $member->id,
            'workspace_id' => $workspace->id,
            'role' => 'member',
        ]);

        $this->actingAs($member)
            ->getJson(route('knowledge.references'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.title', 'Transverse doc');

        // A guest scoped to "Alpha" sees their team's pages, never the
        // transverse ones — whatever the searched title.
        $guest = User::factory()->create();
        Membership::create([
            'user_id' => $guest->id,
            'workspace_id' => $workspace->id,
            'role' => 'guest',
        ]);
        ProjectMember::create([
            'project_id' => $alpha->id,
            'user_id' => $guest->id,
            'role' => 'member',
        ]);

        $this->actingAs($guest)
            ->getJson(route('knowledge.references', ['q' => 'guide']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.title', 'Guide alpha');

        $this->actingAs($guest)
            ->getJson(route('knowledge.references'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.title', 'Guide alpha');

        // A guest with no team at all gets an empty answer.
        $isolatedGuest = User::factory()->create();
        Membership::create([
            'user_id' => $isolatedGuest->id,
            'workspace_id' => $workspace->id,
            'role' => 'guest',
        ]);

        $this->actingAs($isolatedGuest)
            ->getJson(route('knowledge.references'))
            ->assertOk()
            ->assertJsonCount(0);

        // The other workspace answers with its own page only.
        $this->withSession(['workspace_id' => $otherWorkspace->id]);

        $this->actingAs($otherOwner)
            ->getJson(route('knowledge.references'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.title', 'Autre espace');
    }

    public function test_search_knowledge_references_returns_recent_pages_when_query_is_empty(): void
    {
        Queue::fake();
        [$owner, $workspace] = $this->setupWorkspace();
        $project = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);

        $old = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Ancienne page', 'body' => 'Corps.', 'project_id' => $project->id]);
        $recent = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Page récente', 'body' => 'Corps.']);
        $root = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Racine', 'body' => 'Corps.']);
        $subPage = CreateKnowledgePage::run($workspace, $owner, ['title' => 'Sous-page', 'body' => 'Corps.', 'parent_id' => $root->id]);

        // Distinct update moments so the recency order is deterministic.
        $subPage->newQuery()->whereKey($subPage->id)->update(['updated_at' => now()]);
        $recent->newQuery()->whereKey($recent->id)->update(['updated_at' => now()->subMinutes(5)]);
        $root->newQuery()->whereKey($root->id)->update(['updated_at' => now()->subMinutes(10)]);
        $old->newQuery()->whereKey($old->id)->update(['updated_at' => now()->subDays(2)]);

        // No query: every accessible page comes back, non-root sub-pages
        // included, most recently modified first.
        $this->actingAs($owner)
            ->getJson(route('knowledge.references'))
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonPath('0.title', 'Sous-page')
            ->assertJsonPath('1.title', 'Page récente')
            ->assertJsonPath('2.title', 'Racine')
            ->assertJsonPath('3.title', 'Ancienne page');
    }

    public function test_the_query_and_limit_are_capped(): void
    {
        Queue::fake();
        [$owner] = $this->setupWorkspace();

        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => str_repeat('a', 501)]))
            ->assertJsonValidationErrors(['q']);

        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'ok', 'limit' => 0]))
            ->assertJsonValidationErrors(['limit']);

        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['q' => 'ok', 'limit' => 26]))
            ->assertJsonValidationErrors(['limit']);

        // A valid limit inside the bounds is accepted.
        $this->actingAs($owner)
            ->getJson(route('knowledge.references', ['limit' => 25]))
            ->assertOk()
            ->assertJsonCount(0);
    }
}
