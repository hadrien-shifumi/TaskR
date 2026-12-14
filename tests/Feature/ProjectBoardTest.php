<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\SetIssueParent;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\GetProjectHealth;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ProjectBoardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace, 2: Project, 3: array<string, Status>}
     */
    private function setupProjectWithStatuses(string $projectName = 'Site vitrine'): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $project = CreateProject::run($workspace, $owner, ['name' => $projectName]);

        $statuses = [];
        foreach ($workspace->statuses as $status) {
            $statuses[$status->category->value] = $status;
        }

        return [$owner, $workspace, $project, $statuses];
    }

    private function createIssue(Project $project, Status $status, string $title = 'Issue'): void
    {
        CreateIssue::run(app(WorkspaceContext::class)->getOrFail(), [
            'project_id' => $project->id,
            'title' => $title,
            'status_id' => $status->id,
        ]);
    }

    public function test_board_renders_one_column_per_workspace_status_in_order(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Projects/Board/board-page')
                ->has('columns', 4)
                ->where('columns.0.name', 'Backlog')
                ->where('columns.0.category', 'backlog')
                ->where('columns.1.name', 'In Progress')
                ->where('columns.1.category', 'in_progress')
                ->where('columns.2.name', 'Done')
                ->where('columns.2.category', 'done')
                ->where('columns.3.name', 'Cancelled')
                ->where('columns.3.category', 'cancelled'));
    }

    public function test_board_keeps_empty_columns_with_an_empty_issue_list(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('columns.0.id', $statuses['backlog']->id)
                ->has('columns.0.issues', 0));
    }

    public function test_board_groups_project_issues_by_status(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->createIssue($project, $statuses['backlog'], 'B1');
        $this->createIssue($project, $statuses['backlog'], 'B2');
        $this->createIssue($project, $statuses['in_progress'], 'IP1');
        $this->createIssue($project, $statuses['done'], 'D1');

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('columns.0.issues', 2)
                ->where('columns.0.issues.0.title', 'B1')
                ->where('columns.0.issues.1.title', 'B2')
                ->has('columns.1.issues', 1)
                ->where('columns.1.issues.0.title', 'IP1')
                ->has('columns.2.issues', 1)
                ->where('columns.2.issues.0.title', 'D1')
                ->has('columns.3.issues', 0));
    }

    public function test_board_cards_carry_presentation_fields(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $issue = CreateIssue::run(app(WorkspaceContext::class)->getOrFail(), [
            'project_id' => $project->id,
            'title' => 'Webhooks',
            'status_id' => $statuses['in_progress']->id,
            'priority' => 'urgent',
            'due_date' => now()->subDay()->toDateString(),
        ]);
        $issue->assignees()->attach($owner);

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('columns.1.issues.0.id', $issue->id)
                ->where('columns.1.issues.0.title', 'Webhooks')
                ->where('columns.1.issues.0.priority', 'urgent')
                ->where('columns.1.issues.0.dueDate', now()->subDay()->toDateString())
                ->where('columns.1.issues.0.overdue', true)
                ->where('columns.1.issues.0.assignees.0.id', $owner->id)
                ->where('columns.1.issues.0.assignees.0.name', $owner->name));
    }

    public function test_board_excludes_issues_from_other_projects(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();
        $other = CreateProject::run($workspace, $owner, ['name' => 'Autre projet']);
        $this->createIssue($other, $statuses['backlog'], 'Elsewhere');

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('columns.0.issues', 0));
    }

    public function test_board_access_is_denied_cross_workspace(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $intruder = User::factory()->create();
        CreateWorkspace::run($intruder, ['name' => 'Theirs']);

        $this->actingAs($intruder)
            ->get(route('projects.board', $project->id))
            ->assertNotFound();
    }

    public function test_member_can_view_the_board(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();
        $this->createIssue($project, $statuses['backlog'], 'B1');

        $member = User::factory()->create();
        Membership::create([
            'user_id' => $member->id,
            'workspace_id' => $workspace->id,
            'role' => 'member',
        ]);

        // A plain contributor line: the team carries the board access.
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->actingAs($member)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('columns.0.issues', 1));
    }

    public function test_board_includes_the_project_summary(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('project.id', $project->id)
                ->where('project.name', 'Site vitrine'));
    }

    public function test_board_includes_project_health_for_the_pagebar_badge(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Target date passed with an open issue: the project is late.
        $project->forceFill(['target_date' => now()->subDay()->toDateString()])->save();
        $this->createIssue($project, $statuses['backlog'], 'B1');

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('health.status', 'late')
                ->where('health.totalIssues', 1)
                ->where('health.targetDate', now()->subDay()->toDateString()));
    }

    public function test_board_counts_match_project_health(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->createIssue($project, $statuses['backlog'], 'B1');
        $this->createIssue($project, $statuses['backlog'], 'B2');
        $this->createIssue($project, $statuses['in_progress'], 'IP1');
        $this->createIssue($project, $statuses['done'], 'D1');
        $this->createIssue($project, $statuses['cancelled'], 'C1');

        $health = GetProjectHealth::run($project);
        $board = $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk();

        $page = $board->inertiaPage();
        $columns = collect(asArray(asArray($page['props'])['columns']));

        $this->assertSame(
            $health->issuesByCategory['backlog'],
            $columns->firstWhere('category', 'backlog')['issuesCount'],
        );
        $this->assertSame(
            $health->issuesByCategory['in_progress'],
            $columns->firstWhere('category', 'in_progress')['issuesCount'],
        );
        $this->assertSame(
            $health->issuesByCategory['done'],
            $columns->firstWhere('category', 'done')['issuesCount'],
        );
        $this->assertSame(
            $health->issuesByCategory['cancelled'],
            $columns->firstWhere('category', 'cancelled')['issuesCount'],
        );
    }

    private function createIssueIn(Project $project, Status $status, string $title, ?Issue $parent = null): Issue
    {
        $issue = CreateIssue::run(app(WorkspaceContext::class)->getOrFail(), [
            'project_id' => $project->id,
            'title' => $title,
            'status_id' => $status->id,
        ]);

        if ($parent !== null) {
            SetIssueParent::run($issue, $parent->id);
        }

        return $issue;
    }

    /**
     * Every board card of the page, keyed by id.
     *
     * @return array<string, array<string, mixed>>
     */
    private function boardCards(AssertableInertia $page): array
    {
        return collect(asArray(asArray($page->toArray()['props'])['columns']))
            ->flatMap(fn (array $column): array => asArray($column['issues']))
            ->keyBy('id')
            ->all();
    }

    public function test_board_cards_carry_their_parent_and_root_ancestor(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $epic = $this->createIssueIn($project, $statuses['backlog'], 'Epic');
        $story = $this->createIssueIn($project, $statuses['backlog'], 'Story', $epic);
        $task = $this->createIssueIn($project, $statuses['in_progress'], 'Task', $story);

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($epic, $story, $task) {
                $cards = $this->boardCards($page);

                expect($cards[$epic->id]['parent'])->toBeNull()
                    ->and($cards[$epic->id]['root'])->toBeNull()
                    ->and($cards[$story->id]['parent'])->toBe(['id' => $epic->id, 'title' => 'Epic'])
                    ->and($cards[$story->id]['root'])->toBe(['id' => $epic->id, 'title' => 'Epic'])
                    ->and($cards[$task->id]['parent'])->toBe(['id' => $story->id, 'title' => 'Story'])
                    ->and($cards[$task->id]['root'])->toBe(['id' => $epic->id, 'title' => 'Epic']);
            });
    }

    public function test_board_parent_cards_carry_their_children_progress(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $epic = $this->createIssueIn($project, $statuses['backlog'], 'Epic');
        $this->createIssueIn($project, $statuses['done'], 'Done child', $epic);
        $this->createIssueIn($project, $statuses['backlog'], 'Open child', $epic);
        $this->createIssueIn($project, $statuses['cancelled'], 'Cancelled child', $epic);
        $archived = $this->createIssueIn($project, $statuses['done'], 'Archived child', $epic);
        $archived->forceFill(['archived_at' => now()])->save();
        $leaf = $this->createIssueIn($project, $statuses['backlog'], 'Leaf');

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($epic, $leaf) {
                $cards = $this->boardCards($page);

                expect($cards[$epic->id]['childrenProgress'])->toBe(['done' => 1, 'total' => 2])
                    ->and($cards[$leaf->id]['childrenProgress'])->toBe(['done' => 0, 'total' => 0]);
            });
    }

    public function test_board_group_mode_rides_the_filters(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->actingAs($owner)
            ->get(route('projects.board', [$project->id, 'group' => 'parent']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filters.group', 'parent'));

        $this->actingAs($owner)
            ->get(route('projects.board', [$project->id, 'group' => 'bogus']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filters', []));
    }

    public function test_board_shows_children_even_with_the_legacy_parents_param(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $epic = $this->createIssueIn($project, $statuses['backlog'], 'Epic');
        $this->createIssueIn($project, $statuses['backlog'], 'Subtask', $epic);

        $this->actingAs($owner)
            ->get(route('projects.board', [$project->id, 'parents' => '1']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('parentsOnly')
                ->has('columns.0.issues', 2));
    }

    public function test_moving_a_card_uses_the_existing_move_route(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $issue = CreateIssue::run(app(WorkspaceContext::class)->getOrFail(), [
            'project_id' => $project->id,
            'title' => 'Webhooks',
            'status_id' => $statuses['backlog']->id,
        ]);

        $this->actingAs($owner)
            ->post(route('issues.move', $issue->id), ['status_id' => $statuses['done']->id])
            ->assertRedirect();

        $this->assertDatabaseHas('issues', [
            'id' => $issue->id,
            'status_id' => $statuses['done']->id,
        ]);
    }

    public function test_board_payload_includes_issue_creation_options(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->actingAs($owner)
            ->get(route('projects.board', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('labels', 0)
                ->has('members', 1)
                ->where('members.0.id', $owner->id)
                ->has('templates', 0));
    }

    public function test_board_filters_issues_by_assignee(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $teammate = User::factory()->create();
        $assigned = CreateIssue::run(app(WorkspaceContext::class)->getOrFail(), [
            'project_id' => $project->id,
            'title' => 'Assigned',
            'status_id' => $statuses['backlog']->id,
        ]);
        $assigned->assignees()->attach($teammate);
        $this->createIssue($project, $statuses['backlog'], 'Unassigned');

        $this->actingAs($owner)
            ->get(route('projects.board', [$project->id, 'assignee' => (string) $teammate->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.assignee', (string) $teammate->id)
                ->has('columns.0.issues', 1)
                ->where('columns.0.issues.0.title', 'Assigned'));
    }

    public function test_board_ignores_a_non_numeric_assignee_filter(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();
        $this->createIssue($project, $statuses['backlog'], 'B1');

        // A non-numeric assignee is ignored silently: the board stays whole,
        // and the malformed value never rides the filters payload.
        $this->actingAs($owner)
            ->get(route('projects.board', [$project->id, 'assignee' => 'abc']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', [])
                ->has('columns.0.issues', 1));
    }

    public function test_board_ignores_a_malformed_assignee_filter(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();
        $this->createIssue($project, $statuses['backlog'], 'B1');

        // An array-valued assignee param is malformed input: it must not
        // leak into the filters payload, nor filter the board.
        $this->actingAs($owner)
            ->get(route('projects.board', [$project->id, 'assignee' => ['abc']]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', [])
                ->has('columns.0.issues', 1));
    }
}
