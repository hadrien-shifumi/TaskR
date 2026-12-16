<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\TimeTracking\CreateTimeEntry;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ProjectTeamTimeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Freeze the clock on Wednesday 2026-11-04 15:00: the current week
     * runs from Monday 2026-11-02 to Sunday 2026-11-08, and the 8-week
     * retroactivity floor is Monday 2026-10-05.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-04 15:00:00'));
    }

    /**
     * A workspace with one project, its owner (workspace owner AND
     * project owner on the roster — CreateProject auto-onboards the
     * creator) and an issue. The owner carries a fixed name: list-order
     * assertions must not depend on Faker.
     *
     * @return array{0: User, 1: Workspace, 2: Project, 3: Issue}
     */
    private function setupProject(): array
    {
        $owner = User::factory()->create(['name' => 'Zoe']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);
        $issue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Page de profil']);

        return [$owner, $workspace, $project, $issue];
    }

    /**
     * A workspace member teamed on the project with the given roster role.
     */
    private function teamUser(Workspace $workspace, Project $project, string $role): User
    {
        $user = User::factory()->create();
        Membership::create([
            'user_id' => $user->id,
            'workspace_id' => $workspace->id,
            'role' => $role === 'manager' ? 'member' : $role,
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'role' => $role,
        ]);

        return $user;
    }

    /**
     * A workspace member with no row on the project's roster.
     */
    private function outsider(Workspace $workspace, string $role = 'member'): User
    {
        $user = User::factory()->create();
        Membership::create([
            'user_id' => $user->id,
            'workspace_id' => $workspace->id,
            'role' => $role,
        ]);

        return $user;
    }

    // ── 1. La vue d'équipe pour les managers ────────────────────────

    public function test_a_project_manager_sees_the_team_week_grid(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');
        $member = $this->teamUser($workspace, $project, 'member');

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);
        CreateTimeEntry::run($issue, $member, ['hours' => 2, 'worked_at' => '2026-11-03']);

        $this->actingAs($manager)
            ->get(route('my-time.project', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekStart', '2026-11-02')
                ->where('weekEnd', '2026-11-08')
                ->where('weekTotal', 3.5)
                ->where('grid.0.issueId', $issue->id)
                ->where('grid.0.days.2026-11-02', 1.5)
                ->where('grid.0.days.2026-11-03', 2)
                ->where('grid.0.weekTotal', 3.5)
                ->where('entries.0.authorId', $owner->id)
                ->where('entries.0.authorName', $owner->name)
                ->where('entries.1.authorId', $member->id)
                ->where('authorId', null)
                ->where('project.id', $project->id)
                ->where('project.name', 'Site vitrine'));
    }

    public function test_the_workspace_owner_sees_every_team_entry_without_a_roster_row(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $member = $this->teamUser($workspace, $project, 'member');

        // CreateProject auto-onboards the creator as project owner: strip
        // that roster line, so the owner below relies on workspace
        // ownership alone — the rule under test.
        ProjectMember::query()
            ->where('project_id', $project->id)
            ->where('user_id', $owner->id)
            ->delete();

        CreateTimeEntry::run($issue, $member, ['hours' => 2.25, 'worked_at' => '2026-11-05']);

        $this->actingAs($owner)
            ->get(route('my-time.project', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekTotal', 2.25)
                ->where('entries.0.authorId', $member->id));
    }

    // ── 2. Les refus ────────────────────────────────────────────────

    public function test_a_plain_team_member_is_refused(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $member = $this->teamUser($workspace, $project, 'member');

        $this->actingAs($member)
            ->get(route('my-time.project', $project))
            ->assertForbidden();
    }

    public function test_a_team_guest_is_refused(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $guest = $this->teamUser($workspace, $project, 'guest');

        $this->actingAs($guest)
            ->get(route('my-time.project', $project))
            ->assertForbidden();
    }

    public function test_a_user_outside_the_team_gets_not_found(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $member = $this->outsider($workspace, 'member');
        $guest = $this->outsider($workspace, 'guest');

        $this->actingAs($member)
            ->get(route('my-time.project', $project))
            ->assertNotFound();

        $this->actingAs($guest)
            ->get(route('my-time.project', $project))
            ->assertNotFound();
    }

    public function test_unknown_and_foreign_projects_are_not_found(): void
    {
        [$owner, $workspace] = $this->setupProject();

        $otherOwner = User::factory()->create();
        $otherWorkspace = CreateWorkspace::run($otherOwner, ['name' => 'Other WS']);
        app(WorkspaceContext::class)->set($otherWorkspace);
        $otherProject = CreateProject::run($otherWorkspace, $otherOwner, ['name' => 'Other project']);
        app(WorkspaceContext::class)->set($workspace);

        $this->actingAs($owner)
            ->get(route('my-time.project', $otherProject))
            ->assertNotFound();

        $this->actingAs($owner)
            ->get(route('my-time.project', '01J00000000000000000000000'))
            ->assertNotFound();
    }

    // ── 3. Semaine et filtre collaborateur ──────────────────────────

    public function test_a_shared_week_url_is_clamped_with_a_warning(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);

        $this->actingAs($manager)
            ->get(route('my-time.project', ['project' => $project, 'week' => '2026-11-09']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekStart', '2026-11-02')
                ->where('weekTotal', 1.5)
                ->where('warning', __('flash.time_entry.week_clamped')));
    }

    public function test_the_collaborator_filter_narrows_the_week(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');
        $member = $this->teamUser($workspace, $project, 'member');

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);
        CreateTimeEntry::run($issue, $member, ['hours' => 2, 'worked_at' => '2026-11-03']);

        $this->actingAs($manager)
            ->get(route('my-time.project', ['project' => $project, 'author' => $member->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekTotal', 2)
                ->where('authorId', $member->id)
                ->where('entries.0.authorId', $member->id)
                ->where('grid.0.weekTotal', 2));
    }

    public function test_an_unknown_collaborator_filter_is_ignored(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');
        $stranger = User::factory()->create();

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);

        // An author id outside the team never filters anything, and never
        // errors: the whole team's week comes back, no filter is active.
        $this->actingAs($manager)
            ->get(route('my-time.project', ['project' => $project, 'author' => $stranger->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekTotal', 1.5)
                ->where('authorId', null));
    }

    public function test_members_merge_the_roster_and_the_week_authors_sorted_by_name(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');
        $bob = $this->teamUser($workspace, $project, 'member');
        $bob->update(['name' => 'Bob']);
        $manager->update(['name' => 'Marc']);

        // Alice logged time on the week but left the roster: still
        // isolable through the filter, so she appears in the list.
        $alice = User::factory()->create(['name' => 'Alice']);
        Membership::create([
            'user_id' => $alice->id,
            'workspace_id' => $workspace->id,
            'role' => 'member',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $alice->id,
            'role' => 'member',
        ]);
        CreateTimeEntry::run($issue, $alice, ['hours' => 3, 'worked_at' => '2026-11-04']);
        ProjectMember::query()
            ->where('project_id', $project->id)
            ->where('user_id', $alice->id)
            ->delete();

        $this->actingAs($manager)
            ->get(route('my-time.project', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                // The full sorted list, no gap tolerated: the week author
                // (ex-roster) first, then the roster by name — including
                // the project owner "Zoe", auto-onboarded by CreateProject.
                ->where('members.0.name', 'Alice')
                ->where('members.1.name', 'Bob')
                ->where('members.2.name', 'Marc')
                ->where('members.3.name', 'Zoe')
                ->has('members', 4)
                ->where('members.0.id', $alice->id));

        // Alice stays isolable, exactly like a roster member.
        $this->actingAs($manager)
            ->get(route('my-time.project', ['project' => $project, 'author' => $alice->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('weekTotal', 3)
                ->where('authorId', $alice->id));
    }

    // ── 4. Projets archivés et navigation partagée ──────────────────

    public function test_an_archived_project_stays_readable_but_exits_the_nav(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);
        $project->update(['archived_at' => '2026-11-01']);

        $this->actingAs($manager)
            ->get(route('my-time.project', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekTotal', 1.5)
                ->where('navManagedProjects', []));
    }

    public function test_nav_managed_projects_follows_the_manager_rule(): void
    {
        [$owner, $workspace, $project] = $this->setupProject();
        $alpha = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);
        $beta = CreateProject::run($workspace, $owner, ['name' => 'Beta']);

        $manager = $this->teamUser($workspace, $alpha, 'manager');
        $member = $this->teamUser($workspace, $beta, 'member');

        // The workspace owner manages every project, by name order.
        $this->actingAs($owner)
            ->get(route('my-time.show'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('navManagedProjects.0.id', $alpha->id)
                ->where('navManagedProjects.0.name', 'Alpha')
                ->where('navManagedProjects.1.id', $beta->id)
                ->where('navManagedProjects.2.id', $project->id)
                ->has('navManagedProjects', 3));

        // A project manager sees only their project.
        $this->actingAs($manager)
            ->get(route('my-time.show'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('navManagedProjects.0.id', $alpha->id)
                ->has('navManagedProjects', 1));

        // A plain member manages nothing: no sub-menu at all.
        $this->actingAs($member)
            ->get(route('my-time.show'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('navManagedProjects', 0));
    }

    // ── 5. Non-régression de « Mon temps » et du flux JSON ──────────

    public function test_my_time_and_the_json_feed_stay_personal(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $member = $this->teamUser($workspace, $project, 'member');

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);
        CreateTimeEntry::run($issue, $member, ['hours' => 2, 'worked_at' => '2026-11-03']);

        $this->actingAs($owner)
            ->get(route('my-time.show'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Index/index-page')
                ->where('weekTotal', 1.5)
                ->where('entries.0.authorId', $owner->id)
                ->has('entries', 1));

        $this->actingAs($owner)
            ->getJson(route('time-entries.week.show'))
            ->assertOk()
            ->assertJsonPath('weekTotal', 1.5)
            ->assertJsonCount(1, 'entries');
    }

    public function test_the_team_view_is_scoped_to_the_project(): void
    {
        [$owner, $workspace, $project, $issue] = $this->setupProject();
        $manager = $this->teamUser($workspace, $project, 'manager');

        $otherProject = CreateProject::run($workspace, $owner, ['name' => 'Autre']);
        $otherIssue = CreateIssue::run($workspace, ['project_id' => $otherProject->id, 'title' => 'Autre page']);
        ProjectMember::create([
            'project_id' => $otherProject->id,
            'user_id' => $manager->id,
            'role' => 'member',
        ]);

        CreateTimeEntry::run($issue, $owner, ['hours' => 1.5, 'worked_at' => '2026-11-02']);
        CreateTimeEntry::run($otherIssue, $manager, ['hours' => 9, 'worked_at' => '2026-11-03']);

        // The manager reads the team week of "Site vitrine": their own
        // entry on the other project never leaks into it.
        $this->actingAs($manager)
            ->get(route('my-time.project', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyTime/Project/project-page')
                ->where('weekTotal', 1.5)
                ->has('entries', 1)
                ->has('grid', 1));
    }

    public function test_posting_to_the_team_view_is_refused(): void
    {
        [$owner, , $project] = $this->setupProject();

        $this->actingAs($owner)
            ->post(route('my-time.project', $project))
            ->assertStatus(405);
    }
}
