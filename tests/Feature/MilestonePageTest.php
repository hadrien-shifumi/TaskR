<?php

namespace Tests\Feature;

use App\Actions\Issues\ArchiveIssue;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\SetIssueParent;
use App\Actions\Milestones\CreateMilestone;
use App\Actions\Milestones\SetIssueMilestone;
use App\Actions\Milestones\SetMilestoneParent;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\StatusCategory;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class MilestonePageTest extends TestCase
{
    use RefreshDatabase;

    /**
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
     * A milestone carrying one done and one backlog issue, plus a child
     * milestone — the tab's tree and progression fixtures.
     *
     * @return array{0: User, 1: Workspace, 2: Project, 3: Milestone, 4: Milestone}
     */
    private function setupTree(): array
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        $milestone = CreateMilestone::run($project, ['title' => 'Version 1'], $owner);
        $child = CreateMilestone::run($project, ['title' => 'Sous-échéance'], $owner);
        SetMilestoneParent::run($child, $milestone->id, $owner);

        $doneStatus = $workspace->statuses()->where('category', StatusCategory::Done)->firstOrFail();
        $done = CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Terminé',
            'status_id' => $doneStatus->id,
        ]);
        $open = CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'En cours',
        ]);

        SetIssueMilestone::run($done, $milestone->id, $owner);
        SetIssueMilestone::run($open, $milestone->id, $owner);

        return [$owner, $workspace, $project, $milestone, $child];
    }

    /**
     * Attaches a cancelled issue to the milestone — the cancelled
     * tally fixture of the progression.
     */
    private function attachCancelledIssue(Workspace $workspace, Project $project, Milestone $milestone, User $owner): Issue
    {
        $cancelledStatus = $workspace->statuses()->where('category', StatusCategory::Cancelled)->firstOrFail();
        $issue = CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Annulé',
            'status_id' => $cancelledStatus->id,
        ]);
        SetIssueMilestone::run($issue, $milestone->id, $owner);

        return $issue;
    }

    // ── Onglet Échéances ────────────────────────────────────────────

    public function test_projects_milestones_tab_renders_cards_with_parent_and_progress(): void
    {
        [$owner, $workspace, $project, $milestone, $child] = $this->setupTree();

        $this->actingAs($owner)
            ->get(route('projects.milestones', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Projects/Milestones/milestones-page')
                ->where('project.id', $project->id)
                ->has('milestones', 2)
                ->where('milestones.0.id', $child->id)
                ->where('milestones.0.parentId', $milestone->id)
                ->where('milestones.0.totalIssues', 0)
                ->where('milestones.0.doneIssues', 0)
                ->where('milestones.1.id', $milestone->id)
                ->where('milestones.1.parentId', null)
                ->where('milestones.1.totalIssues', 2)
                ->where('milestones.1.doneIssues', 1)
                ->where('canContribute', true)
                ->where('canManage', true));
    }

    public function test_projects_milestones_tab_counts_cancelled_issues(): void
    {
        [$owner, $workspace, $project, $milestone] = $this->setupTree();
        $this->attachCancelledIssue($workspace, $project, $milestone, $owner);

        $this->actingAs($owner)
            ->get(route('projects.milestones', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('milestones.1.totalIssues', 3)
                ->where('milestones.1.doneIssues', 1)
                ->where('milestones.1.cancelledIssues', 1));
    }

    public function test_projects_milestones_tab_flags_permissions_for_a_guest(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();

        // D7: the roster line carries the rights — a workspace guest
        // rostered Member contributes; the flags say so.
        $guest = User::factory()->create();
        Membership::create([
            'user_id' => $guest->id,
            'workspace_id' => $workspace->id,
            'role' => 'guest',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $guest->id,
            'role' => 'member',
        ]);

        $this->actingAs($guest)
            ->get(route('projects.milestones', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canContribute', true)
                ->where('canManage', false));

        // The roster Guest line, on the contrary, never writes.
        $projectGuest = User::factory()->create();
        Membership::create([
            'user_id' => $projectGuest->id,
            'workspace_id' => $workspace->id,
            'role' => 'member',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $projectGuest->id,
            'role' => 'guest',
        ]);

        $this->actingAs($projectGuest)
            ->get(route('projects.milestones', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canContribute', false)
                ->where('canManage', false));
    }

    public function test_projects_milestones_tab_is_404_out_of_perimeter(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $outOfScope = CreateProject::run($workspace, $owner, ['name' => 'Beta']);

        $guest = User::factory()->create();
        Membership::create([
            'user_id' => $guest->id,
            'workspace_id' => $workspace->id,
            'role' => 'guest',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $guest->id,
            'role' => 'member',
        ]);

        $this->actingAs($guest)
            ->get(route('projects.milestones', $outOfScope))
            ->assertNotFound();
    }

    // ── Page de détail ──────────────────────────────────────────────

    public function test_milestones_show_page_renders_issues_children_and_stats(): void
    {
        [$owner, $workspace, $project, $milestone, $child] = $this->setupTree();

        $this->actingAs($owner)
            ->get(route('milestones.show', $milestone))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Milestones/Show/show-page')
                ->where('milestone.id', $milestone->id)
                ->where('milestone.title', 'Version 1')
                ->where('milestone.totalIssues', 2)
                ->where('milestone.doneIssues', 1)
                ->has('milestone.issues', 2)
                ->has('milestone.children', 1)
                ->where('milestone.children.0.id', $child->id)
                ->where('project.id', $project->id)
                ->where('canContribute', true)
                ->where('canManage', true));
    }

    public function test_milestones_show_page_counts_cancelled_issues(): void
    {
        [$owner, $workspace, $project, $milestone] = $this->setupTree();
        $this->attachCancelledIssue($workspace, $project, $milestone, $owner);

        $this->actingAs($owner)
            ->get(route('milestones.show', $milestone))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('milestone.totalIssues', 3)
                ->where('milestone.doneIssues', 1)
                ->where('milestone.cancelledIssues', 1));
    }

    public function test_milestone_counts_ignore_archived_cancelled_issues(): void
    {
        [$owner, $workspace, $project, $milestone] = $this->setupTree();
        $cancelled = $this->attachCancelledIssue($workspace, $project, $milestone, $owner);
        ArchiveIssue::run($cancelled, $owner);

        $this->actingAs($owner)
            ->get(route('milestones.show', $milestone))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('milestone.totalIssues', 2)
                ->where('milestone.doneIssues', 1)
                ->where('milestone.cancelledIssues', 0));
    }

    public function test_milestones_show_page_is_404_out_of_perimeter(): void
    {
        [$owner, $workspace, $project] = $this->setupWorkspace();
        $otherProject = CreateProject::run($workspace, $owner, ['name' => 'Beta']);
        $milestone = CreateMilestone::run($otherProject, ['title' => 'V1'], $owner);

        $guest = User::factory()->create();
        Membership::create([
            'user_id' => $guest->id,
            'workspace_id' => $workspace->id,
            'role' => 'guest',
        ]);
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $guest->id,
            'role' => 'member',
        ]);

        $this->actingAs($guest)
            ->get(route('milestones.show', $milestone))
            ->assertNotFound();
    }

    // ── Flux JSON ───────────────────────────────────────────────────

    public function test_milestones_json_feed_carries_parent_and_progress(): void
    {
        [$owner, $workspace, $project, $milestone] = $this->setupTree();

        $this->actingAs($owner)
            ->get(route('milestones.index', $project))
            ->assertOk()
            ->assertJsonPath('milestones.1.id', $milestone->id)
            ->assertJsonPath('milestones.1.parentId', null)
            ->assertJsonPath('milestones.1.totalIssues', 2)
            ->assertJsonPath('milestones.1.doneIssues', 1);
    }

    public function test_milestones_json_feed_carries_cancelled_count(): void
    {
        [$owner, $workspace, $project, $milestone] = $this->setupTree();
        $this->attachCancelledIssue($workspace, $project, $milestone, $owner);

        $this->actingAs($owner)
            ->get(route('milestones.index', $project))
            ->assertOk()
            ->assertJsonPath('milestones.1.totalIssues', 3)
            ->assertJsonPath('milestones.1.doneIssues', 1)
            ->assertJsonPath('milestones.1.cancelledIssues', 1);
    }

    public function test_milestones_show_page_exposes_the_parent_of_each_issue(): void
    {
        [$owner, $workspace, $project, $milestone] = $this->setupTree();
        $parent = $milestone->issues()->orderBy('created_at')->firstOrFail();
        $child = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Enfant']);
        SetIssueParent::run($child, $parent->id, $owner);

        $this->actingAs($owner)
            ->get(route('milestones.show', $milestone))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('milestone.issues', 3)
                ->where('milestone.issues.0.parentId', null)
                ->where('milestone.issues.2.id', $child->id)
                ->where('milestone.issues.2.parentId', $parent->id));
    }
}
