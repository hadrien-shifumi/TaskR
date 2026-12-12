<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueSearchTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A workspace with one project and three issues.
     *
     * @return array{0: User, 1: Workspace, 2: Project}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        return [$owner, $workspace, $project];
    }

    /**
     * A guest scoped to the "Alpha" project, with an in-scope and an
     * out-of-scope issue.
     *
     * @return array{0: User, 1: Workspace, 2: Issue, 3: Issue}
     */
    private function setupScopedGuest(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $inScope = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
        $outOfScope = CreateProject::run($workspace, $owner, ['name' => 'Beta']);

        $inScopeIssue = CreateIssue::run($workspace, ['project_id' => $inScope->id, 'title' => 'Dans le perimetre']);
        $outOfScopeIssue = CreateIssue::run($workspace, ['project_id' => $outOfScope->id, 'title' => 'Hors perimetre']);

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

        return [$guest, $workspace, $inScopeIssue, $outOfScopeIssue];
    }

    public function test_search_finds_issues_by_title_within_the_workspace(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $issue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Page de profil']);
        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Facturation']);

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'profil']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $issue->id)
            ->assertJsonPath('0.title', 'Page de profil')
            ->assertJsonPath('0.projectId', $project->id)
            ->assertJsonPath('0.projectName', 'Site vitrine');
    }

    public function test_issues_of_another_workspace_are_never_returned(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Page de profil']);

        $otherOwner = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($otherOwner, ['name' => 'Other WS']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $otherProject = CreateProject::run($otherWorkspace, $otherOwner, ['name' => 'Other project']);
        CreateIssue::run($otherWorkspace, ['project_id' => $otherProject->id, 'title' => 'Page de profil']);

        // Back to the first workspace, explicitly.
        $this->withSession(['workspace_id' => $workspace->id]);

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'profil']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.projectId', $project->id);
    }

    public function test_search_is_scoped_to_the_guest_perimeter(): void
    {
        [$guest, , $inScopeIssue, $outOfScopeIssue] = $this->setupScopedGuest();

        $this->actingAs($guest)
            ->getJson(route('issues.search', ['q' => 'perimetre']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $inScopeIssue->id);

        // The out-of-scope ticket is invisible even when named exactly.
        $this->actingAs($guest)
            ->getJson(route('issues.search', ['q' => $outOfScopeIssue->title]))
            ->assertOk()
            ->assertJsonCount(0);

        // …and the guest may still find its own in-scope ticket by title.
        $this->actingAs($guest)
            ->getJson(route('issues.search', ['q' => $inScopeIssue->title]))
            ->assertOk()
            ->assertJsonCount(1);
    }

    public function test_search_issues_returns_recent_accessible_issues_when_query_is_empty(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $oldest = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Alpha premier']);
        $middle = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Alpha deuxième']);
        $newest = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Alpha troisième']);
        $archived = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Alpha au placard']);
        $archived->update(['archived_at' => now()]);

        // Distinct creation moments so the recency order is deterministic.
        $oldest->newQuery()->whereKey($oldest->id)->update(['created_at' => now()->subDays(2)]);
        $middle->newQuery()->whereKey($middle->id)->update(['created_at' => now()->subDay()]);

        $this->actingAs($owner)
            ->getJson(route('issues.search'))
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonPath('0.id', $newest->id)
            ->assertJsonPath('0.projectName', 'Site vitrine')
            ->assertJsonPath('1.id', $middle->id)
            ->assertJsonPath('2.id', $oldest->id);

        // The explicitly empty query behaves exactly the same way.
        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => '']))
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonPath('0.id', $newest->id);

        // The guest perimeter applies to the empty query as well.
        [$guest, , $inScopeIssue] = $this->setupScopedGuest();

        $this->actingAs($guest)
            ->getJson(route('issues.search'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $inScopeIssue->id);
    }

    public function test_search_issues_matches_title_and_identifier_within_team_scope(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $issue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Rapport annuel']);
        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Compte client']);

        // By title fragment, with the project context in the payload.
        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'annuel']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $issue->id)
            ->assertJsonPath('0.projectName', 'Site vitrine');

        // By identifier prefix, like the "copy identifier" button value —
        // long enough to be unique: two tickets created in the same second
        // share the leading (timestamp) characters of their ULIDs.
        $prefix = substr(strtoupper($issue->id), 0, 18);

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => $prefix]))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $issue->id);

        // Another workspace is never searched, even for the same title.
        $otherOwner = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($otherOwner, ['name' => 'Other WS']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $otherProject = CreateProject::run($otherWorkspace, $otherOwner, ['name' => 'Other project']);
        CreateIssue::run($otherWorkspace, ['project_id' => $otherProject->id, 'title' => 'Rapport annuel']);

        $this->withSession(['workspace_id' => $otherWorkspace->id]);

        $this->actingAs($otherOwner)
            ->getJson(route('issues.search', ['q' => 'annuel']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.projectName', 'Other project');
    }

    public function test_archived_issues_are_not_returned_by_the_search(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $archivedIssue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Rapport annuel']);
        $activeIssue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Compte client']);

        $archivedIssue->update(['archived_at' => now()]);

        // The archived issue never surfaces, even by its own words.
        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'rapport']))
            ->assertOk()
            ->assertJsonCount(0);

        // The active sibling of the same workspace still answers the search.
        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'compte']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $activeIssue->id);
    }

    public function test_search_matches_an_identifier_prefix(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $issue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Sans mot cle']);

        $prefix = substr(strtoupper($issue->id), 0, 7);

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => $prefix]))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $issue->id);
    }

    public function test_the_query_is_optional_and_capped(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Ticket valable']);

        // An empty query is now valid and answers with recent issues.
        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => '']))
            ->assertOk()
            ->assertJsonCount(1);

        // The caps stay: the query is bounded, the limit too.
        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => str_repeat('a', 501)]))
            ->assertJsonValidationErrors(['q']);

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'ok', 'limit' => 0]))
            ->assertJsonValidationErrors(['limit']);

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'ok', 'limit' => 26]))
            ->assertJsonValidationErrors(['limit']);
    }

    public function test_the_limit_is_respected(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        foreach (['Alpha un', 'Alpha deux', 'Alpha trois'] as $title) {
            CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => $title]);
        }

        $this->actingAs($owner)
            ->getJson(route('issues.search', ['q' => 'alpha', 'limit' => 2]))
            ->assertOk()
            ->assertJsonCount(2);
    }
}
