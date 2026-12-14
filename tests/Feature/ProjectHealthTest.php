<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\MoveIssue;
use App\Actions\Issues\SetIssueParent;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\GetProjectHealth;
use App\Actions\TimeTracking\CreateTimeEntry;
use App\Actions\TimeTracking\SetIssueEstimate;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ProjectHealth;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ProjectHealthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Setup: workspace with default statuses, a project, and issues.
     *
     * @return array{0: User, 1: Workspace, 2: Project, 3: array<string, Status>}
     */
    private function setupProjectWithStatuses(): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        $statuses = [];
        foreach ($workspace->statuses as $status) {
            $statuses[$status->category->value] = $status;
        }

        return [$owner, $workspace, $project, $statuses];
    }

    /**
     * Create an issue in a project with a given status category.
     *
     * @param  array<string, Status>  $statuses
     */
    private function createIssue(Project $project, array $statuses, string $category, string $title = 'Issue', ?string $dueDate = null): Issue
    {
        return CreateIssue::run(app(WorkspaceContext::class)->getOrFail(), [
            'project_id' => $project->id,
            'title' => $title,
            'status_id' => $statuses[$category]->id,
            'due_date' => $dueDate,
        ]);
    }

    /**
     * Set created_at and target_date on a project (bypassing fillable).
     */
    private function setProjectDates(Project $project, string $createdAt, ?string $targetDate): Project
    {
        DB::table('projects')->where('id', $project->id)->update([
            'created_at' => $createdAt,
            'target_date' => $targetDate,
        ]);

        return $project->fresh();
    }

    // ── 5.1 Tests de la formule de projection ───────────────────────

    public function test_project_without_target_date_has_no_projection(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();
        $this->createIssue($project, $statuses, 'backlog');

        $health = GetProjectHealth::run($project);

        $this->assertNull($health->status);
        $this->assertNull($health->expectedPercentage);
    }

    public function test_project_in_time_is_ok(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Created 10 days ago, target in 90 days → expected ~10%.
        $project = $this->setProjectDates(
            $project,
            now()->subDays(10)->toDateTimeString(),
            now()->addDays(90)->toDateString(),
        );

        $this->createIssue($project, $statuses, 'done', 'Done 1');
        $this->createIssue($project, $statuses, 'done', 'Done 2');
        for ($i = 1; $i <= 8; $i++) {
            $this->createIssue($project, $statuses, 'backlog', "Todo {$i}");
        }

        $health = GetProjectHealth::run($project);

        $this->assertSame('ok', $health->status);
        $this->assertSame(20.0, $health->completionPercentage);
    }

    public function test_project_at_risk_when_behind_expected(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Created 50 days ago, target in 50 days → expected ~50%.
        $project = $this->setProjectDates(
            $project,
            now()->subDays(50)->toDateTimeString(),
            now()->addDays(50)->toDateString(),
        );

        // Only 10% done (1 of 10).
        $this->createIssue($project, $statuses, 'done', 'Done 1');
        for ($i = 2; $i <= 10; $i++) {
            $this->createIssue($project, $statuses, 'backlog', "Todo {$i}");
        }

        $health = GetProjectHealth::run($project);

        $this->assertSame('at-risk', $health->status);
        $this->assertSame(10.0, $health->completionPercentage);
        $this->assertNotNull($health->expectedPercentage);
        $this->assertGreaterThan(40.0, $health->expectedPercentage);
        $this->assertLessThan(60.0, $health->expectedPercentage);
    }

    public function test_project_late_when_target_date_passed_and_incomplete(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Target date was yesterday.
        $project = $this->setProjectDates(
            $project,
            now()->subDays(30)->toDateTimeString(),
            now()->subDay()->toDateString(),
        );

        // 30% done.
        $this->createIssue($project, $statuses, 'done', 'Done 1');
        $this->createIssue($project, $statuses, 'done', 'Done 2');
        $this->createIssue($project, $statuses, 'done', 'Done 3');
        for ($i = 1; $i <= 7; $i++) {
            $this->createIssue($project, $statuses, 'backlog', "Todo {$i}");
        }

        $health = GetProjectHealth::run($project);

        $this->assertSame('late', $health->status);
        $this->assertSame(30.0, $health->completionPercentage);
    }

    public function test_project_ok_when_target_date_passed_but_100_percent_complete(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $project = $this->setProjectDates(
            $project,
            now()->subDays(30)->toDateTimeString(),
            now()->subDay()->toDateString(),
        );

        // Every issue is done: the passed target date does not make it late.
        $this->createIssue($project, $statuses, 'done', 'Done 1');
        $this->createIssue($project, $statuses, 'done', 'Done 2');
        $this->createIssue($project, $statuses, 'done', 'Done 3');

        $health = GetProjectHealth::run($project);

        $this->assertSame('ok', $health->status);
        $this->assertSame(100.0, $health->completionPercentage);
    }

    public function test_expected_percentage_is_clamped_to_bounds(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Target date in the past → expected = 100% (clamped).
        $project = $this->setProjectDates(
            $project,
            now()->subDays(10)->toDateTimeString(),
            now()->subDays(5)->toDateString(),
        );

        $this->createIssue($project, $statuses, 'backlog');

        $health = GetProjectHealth::run($project);

        $this->assertSame(100.0, $health->expectedPercentage);
        $this->assertSame('late', $health->status);
    }

    public function test_project_without_issues_is_ok(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $project = $this->setProjectDates(
            $project,
            now()->toDateTimeString(),
            now()->addDays(30)->toDateString(),
        );

        $health = GetProjectHealth::run($project);

        $this->assertSame('ok', $health->status);
        $this->assertSame(0, $health->totalIssues);
        $this->assertNull($health->completionPercentage);
    }

    public function test_target_date_equal_or_before_created_at_means_expected_100(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // target_date <= created_at → expected = 100% immediately.
        $project = $this->setProjectDates(
            $project,
            now()->subDays(10)->toDateTimeString(),
            now()->subDays(10)->toDateString(),
        );

        $this->createIssue($project, $statuses, 'backlog');

        $health = GetProjectHealth::run($project);

        $this->assertSame(100.0, $health->expectedPercentage);
        $this->assertSame('late', $health->status);
    }

    // ── 5.2 Tests des indicateurs avec fixtures ─────────────────────

    public function test_category_counts_and_completion_percentage(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // 3 backlog, 2 in_progress, 4 done, 1 cancelled = 10 issues.
        // Completion counts done only over the total: 4/10 = 40%.
        for ($i = 0; $i < 3; $i++) {
            $this->createIssue($project, $statuses, 'backlog', "Backlog {$i}");
        }
        for ($i = 0; $i < 2; $i++) {
            $this->createIssue($project, $statuses, 'in_progress', "In Progress {$i}");
        }
        for ($i = 0; $i < 4; $i++) {
            $this->createIssue($project, $statuses, 'done', "Done {$i}");
        }
        $this->createIssue($project, $statuses, 'cancelled', 'Cancelled 1');

        $health = GetProjectHealth::run($project);

        $this->assertSame(3, $health->issuesByCategory['backlog']);
        $this->assertSame(2, $health->issuesByCategory['in_progress']);
        $this->assertSame(4, $health->issuesByCategory['done']);
        $this->assertSame(1, $health->issuesByCategory['cancelled']);
        $this->assertSame(10, $health->totalIssues);
        $this->assertSame(40.0, $health->completionPercentage);
    }

    public function test_completion_percentage_counts_done_issues_only_over_the_total(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Maquette scenario (project-health): "12 done + 1 cancelled sur 17"
        // issues → 71 %. Cancelled issues count in the total but not as done:
        // 12/17 = 70.6%.
        for ($i = 0; $i < 12; $i++) {
            $this->createIssue($project, $statuses, 'done', "Done {$i}");
        }
        $this->createIssue($project, $statuses, 'cancelled', 'Cancelled 1');
        for ($i = 0; $i < 4; $i++) {
            $this->createIssue($project, $statuses, 'backlog', "Todo {$i}");
        }

        $health = GetProjectHealth::run($project);

        $this->assertSame(17, $health->totalIssues);
        $this->assertSame(12, $health->issuesByCategory['done']);
        $this->assertSame(1, $health->issuesByCategory['cancelled']);
        $this->assertSame(70.6, $health->completionPercentage);
    }

    public function test_cancelled_issues_do_not_count_as_done_for_the_projection(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $project = $this->setProjectDates(
            $project,
            now()->subDays(30)->toDateTimeString(),
            now()->subDay()->toDateString(),
        );

        // 2 done + 1 cancelled of 3: cancelled counts in the total but not
        // as done, so the project is not complete and the passed target
        // date makes it late.
        $this->createIssue($project, $statuses, 'done', 'Done 1');
        $this->createIssue($project, $statuses, 'done', 'Done 2');
        $this->createIssue($project, $statuses, 'cancelled', 'Cancelled 1');

        $health = GetProjectHealth::run($project);

        $this->assertSame(66.7, $health->completionPercentage);
        $this->assertSame('late', $health->status);
    }

    public function test_overdue_issues_are_counted(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // One overdue in_progress issue.
        $this->createIssue($project, $statuses, 'in_progress', 'Overdue', now()->subDay()->toDateString());
        // One overdue done issue (not counted).
        $this->createIssue($project, $statuses, 'done', 'Done but late', now()->subDay()->toDateString());
        // One not overdue.
        $this->createIssue($project, $statuses, 'backlog', 'Future', now()->addDay()->toDateString());

        $health = GetProjectHealth::run($project);

        $this->assertSame(1, $health->overdueIssues);
    }

    public function test_consumption_ratio_is_calculated(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $issue1 = $this->createIssue($project, $statuses, 'in_progress', 'Issue 1');
        $issue2 = $this->createIssue($project, $statuses, 'in_progress', 'Issue 2');

        SetIssueEstimate::run($issue1, 6.0);
        SetIssueEstimate::run($issue2, 4.0);

        CreateTimeEntry::run($issue1, $owner, ['hours' => 5]);
        CreateTimeEntry::run($issue2, $owner, ['hours' => 3]);

        $health = GetProjectHealth::run($project);

        $this->assertSame(10.0, $health->estimatedHours);
        $this->assertSame(8.0, $health->loggedHours);
        $this->assertSame(80.0, $health->consumptionRatio);
    }

    public function test_consumption_ratio_is_null_when_no_estimates(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $issue = $this->createIssue($project, $statuses, 'in_progress');
        CreateTimeEntry::run($issue, $owner, ['hours' => 3]);

        $health = GetProjectHealth::run($project);

        $this->assertSame(0.0, $health->estimatedHours);
        $this->assertSame(3.0, $health->loggedHours);
        $this->assertNull($health->consumptionRatio);
    }

    // ── Ratio de consommation : périmètre travail ouvert ────────────

    public function test_consumption_ratio_ignores_done_issues_without_logged_time(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $issue = $this->createIssue($project, $statuses, 'done', 'Done without tracking');
        SetIssueEstimate::run($issue, 10.0);

        $health = GetProjectHealth::run($project);

        // L'estimation d'une issue terminée ne compte plus dans la santé.
        $this->assertSame(0.0, $health->estimatedHours);
        $this->assertSame(0.0, $health->loggedHours);
        $this->assertNull($health->consumptionRatio);
    }

    public function test_consumption_ratio_ignores_done_issues_with_partial_logged_time(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $done = $this->createIssue($project, $statuses, 'done', 'Done partially tracked');
        SetIssueEstimate::run($done, 10.0);
        CreateTimeEntry::run($done, $owner, ['hours' => 2]);

        $open = $this->createIssue($project, $statuses, 'in_progress', 'Open');
        SetIssueEstimate::run($open, 4.0);
        CreateTimeEntry::run($open, $owner, ['hours' => 1]);

        $health = GetProjectHealth::run($project);

        $this->assertSame(4.0, $health->estimatedHours);
        $this->assertSame(1.0, $health->loggedHours);
        $this->assertSame(25.0, $health->consumptionRatio);
    }

    public function test_consumption_ratio_ignores_cancelled_issues(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $cancelled = $this->createIssue($project, $statuses, 'cancelled', 'Cancelled');
        SetIssueEstimate::run($cancelled, 5.0);

        $open = $this->createIssue($project, $statuses, 'backlog', 'Open');
        SetIssueEstimate::run($open, 5.0);

        $health = GetProjectHealth::run($project);

        $this->assertSame(5.0, $health->estimatedHours);
        $this->assertSame(0.0, $health->loggedHours);
        $this->assertSame(0.0, $health->consumptionRatio);
    }

    public function test_consumption_ratio_counts_backlog_and_in_progress_issues(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $backlog = $this->createIssue($project, $statuses, 'backlog', 'Backlog');
        $inProgress = $this->createIssue($project, $statuses, 'in_progress', 'In progress');
        SetIssueEstimate::run($backlog, 6.0);
        SetIssueEstimate::run($inProgress, 4.0);
        CreateTimeEntry::run($backlog, $owner, ['hours' => 5]);
        CreateTimeEntry::run($inProgress, $owner, ['hours' => 3]);

        $health = GetProjectHealth::run($project);

        $this->assertSame(10.0, $health->estimatedHours);
        $this->assertSame(8.0, $health->loggedHours);
        $this->assertSame(80.0, $health->consumptionRatio);
    }

    public function test_consumption_ratio_is_null_when_only_done_issues_have_estimates(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Exemple de la réflexion métier : 2 issues de 10 h en DONE, 0 h logguées.
        $issue1 = $this->createIssue($project, $statuses, 'done', 'Done 1');
        $issue2 = $this->createIssue($project, $statuses, 'done', 'Done 2');
        SetIssueEstimate::run($issue1, 10.0);
        SetIssueEstimate::run($issue2, 10.0);

        $health = GetProjectHealth::run($project);

        $this->assertSame(0.0, $health->estimatedHours);
        $this->assertSame(0.0, $health->loggedHours);
        $this->assertNull($health->consumptionRatio);
    }

    public function test_logged_hours_ignore_time_entries_of_done_issues(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $done = $this->createIssue($project, $statuses, 'done', 'Done');
        CreateTimeEntry::run($done, $owner, ['hours' => 3]);

        $open = $this->createIssue($project, $statuses, 'in_progress', 'Open');
        CreateTimeEntry::run($open, $owner, ['hours' => 2]);

        $health = GetProjectHealth::run($project);

        $this->assertSame(2.0, $health->loggedHours);
    }

    // ── 5.3 Tests feature ───────────────────────────────────────────

    public function test_health_recalculates_when_issue_status_changes(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $project = $this->setProjectDates(
            $project,
            now()->subDays(50)->toDateTimeString(),
            now()->addDays(50)->toDateString(),
        );

        $issue = $this->createIssue($project, $statuses, 'backlog', 'Issue 1');
        $this->createIssue($project, $statuses, 'backlog', 'Issue 2');

        // Initially 0% → at-risk (expected ~50%).
        $health = GetProjectHealth::run($project);
        $this->assertSame('at-risk', $health->status);
        $this->assertSame(0.0, $health->completionPercentage);

        // Move one issue to done → 50% → should be ok (at expected pace).
        MoveIssue::run($issue, $statuses['done']->id);

        $health = GetProjectHealth::run($project);
        $this->assertSame(50.0, $health->completionPercentage);
        // 50% >= expected ~50% → ok (or close enough).
        $this->assertContains($health->status, ['ok', 'at-risk']);
    }

    public function test_member_can_view_project_health(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $member = User::factory()->create();
        Membership::create([
            'user_id' => $member->id,
            'workspace_id' => $workspace->id,
            'role' => 'member',
        ]);

        // A plain contributor line: the team carries the health access.
        ProjectMember::create([
            'project_id' => $project->id,
            'user_id' => $member->id,
            'role' => 'member',
        ]);

        $this->createIssue($project, $statuses, 'backlog');

        $this->actingAs($member)
            ->get(route('projects.health', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Projects/Health/health-page')
                ->where('project.id', $project->id)
                ->where('project.name', $project->name)
                // Member does NOT see global KPIs (restricted by role)
                ->where('health', null)
                ->where('canSeeGlobalKpis', false)
                // Member sees their own workload
                ->has('myWorkload')
                ->where('myWorkload.userId', $member->id));
    }

    public function test_health_page_lists_the_late_issues_of_the_project(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $overdueOpen = $this->createIssue($project, $statuses, 'in_progress', 'Late open issue', now()->subDays(2)->toDateString());
        $this->createIssue($project, $statuses, 'done', 'Late but done', now()->subDays(2)->toDateString());
        $this->createIssue($project, $statuses, 'backlog', 'On time issue', now()->addDays(5)->toDateString());

        $this->actingAs($owner)
            ->get(route('projects.health', $project->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('lateIssues', 1)
                ->where('lateIssues.0.id', $overdueOpen->id)
                ->where('lateIssues.0.title', 'Late open issue')
                ->where('lateIssues.0.statusName', 'In Progress')
                ->where('lateIssues.0.statusCategory', 'in_progress')
                ->where('lateIssues.0.dueDate', now()->subDays(2)->toDateString()));
    }

    public function test_cross_workspace_access_is_denied(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $intruder = User::factory()->create();
        CreateWorkspace::run($intruder, ['name' => 'Theirs']);

        $this->actingAs($intruder)
            ->get(route('projects.health', $project->id))
            ->assertNotFound();
    }

    // ── 5.4 Test feature : vue d'ensemble de la liste des projets ───

    public function test_projects_list_includes_health_data(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $project = $this->setProjectDates(
            $project,
            now()->toDateTimeString(),
            now()->addDays(30)->toDateString(),
        );

        $this->createIssue($project, $statuses, 'done', 'Done 1');
        $this->createIssue($project, $statuses, 'backlog', 'Todo 1');

        $project2 = CreateProject::run($workspace, $owner, ['name' => 'AAA Second project']);
        $this->createIssue($project2, $statuses, 'backlog', 'Todo A');

        $this->actingAs($owner)
            ->get(route('projects.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Projects/Index/index-page')
                ->has('projects.active', 2)
                // Projects are ordered by name: "AAA Second project" comes first.
                ->where('projects.active.0.name', 'AAA Second project')
                ->where('projects.active.0.health.totalIssues', 1)
                ->where('projects.active.0.health.completionPercentage', 0)
                ->where('projects.active.0.health.status', null)
                ->where('projects.active.1.name', 'Site vitrine')
                ->where('projects.active.1.health.totalIssues', 2)
                ->where('projects.active.1.health.completionPercentage', 50)
                ->where('projects.active.1.health.status', 'ok')
                ->where('projects.active.1.targetDate', $project->target_date->toDateString())
            );
    }

    // ── Tests d'action AsObject ─────────────────────────────────────

    public function test_get_project_health_runs_as_object(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->createIssue($project, $statuses, 'backlog');

        $health = GetProjectHealth::run($project);

        $this->assertInstanceOf(ProjectHealth::class, $health);
        $this->assertSame(1, $health->totalIssues);
    }

    // ── 5.5 Complétion pondérée + complétion feuilles ───────────────

    public function test_weighted_completion_is_null_when_no_issue_is_estimated(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->createIssue($project, $statuses, 'backlog');

        $health = GetProjectHealth::run($project);

        $this->assertNull($health->weightedCompletionPercentage);
    }

    public function test_weighted_completion_uses_estimated_done_over_all_estimates(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $done = $this->createIssue($project, $statuses, 'done', 'Done');
        SetIssueEstimate::run($done, 4.0);

        $open = $this->createIssue($project, $statuses, 'in_progress', 'Open');
        SetIssueEstimate::run($open, 6.0);

        $cancelled = $this->createIssue($project, $statuses, 'cancelled', 'Cancelled');
        SetIssueEstimate::run($cancelled, 2.0);

        $health = GetProjectHealth::run($project);

        // 4 done sur 12 estimés (annulés compris) : 33,3 %.
        $this->assertSame(33.3, $health->weightedCompletionPercentage);
    }

    public function test_weighted_completion_excludes_cancelled_issues_from_numerator(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $done = $this->createIssue($project, $statuses, 'done', 'Done');
        SetIssueEstimate::run($done, 4.0);

        $cancelled = $this->createIssue($project, $statuses, 'cancelled', 'Cancelled');
        SetIssueEstimate::run($cancelled, 4.0);

        $health = GetProjectHealth::run($project);

        // 4 done sur 8 estimés : 50 % — pas 100 %.
        $this->assertSame(50.0, $health->weightedCompletionPercentage);
    }

    public function test_leaf_completion_excludes_parents_with_children(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $parent = $this->createIssue($project, $statuses, 'done', 'Parent');
        $childDone = $this->createIssue($project, $statuses, 'done', 'Child done');
        SetIssueParent::run($childDone, $parent->id);
        $leafDone = $this->createIssue($project, $statuses, 'done', 'Leaf done');
        $leafOpen = $this->createIssue($project, $statuses, 'backlog', 'Leaf open');

        $health = GetProjectHealth::run($project);

        // Raw: 3 done over 4 issues (75 %). Leaves: 2 done over 3 leaves —
        // the parent is a container, its child is a leaf.
        $this->assertSame(75.0, $health->completionPercentage);
        $this->assertSame(66.7, $health->leafCompletionPercentage);
    }

    public function test_parent_with_only_archived_children_counts_as_leaf(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $parent = $this->createIssue($project, $statuses, 'backlog', 'Parent');
        $archivedDone = $this->createIssue($project, $statuses, 'done', 'Archived done');
        SetIssueParent::run($archivedDone, $parent->id);
        $archivedDone->update(['archived_at' => now()]);

        $health = GetProjectHealth::run($project);

        // Archived children leave the calculations: the parent is a leaf,
        // open and not done → 0 %, never 33 %.
        $this->assertSame(0.0, $health->completionPercentage);
        $this->assertSame(0.0, $health->leafCompletionPercentage);
    }

    public function test_leaf_completion_counts_cancelled_leaves_in_denominator_only(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->createIssue($project, $statuses, 'done', 'Leaf done');
        $this->createIssue($project, $statuses, 'cancelled', 'Leaf cancelled');

        $health = GetProjectHealth::run($project);

        // 1 done over 2 leaves: 50 % — not 100 %.
        $this->assertSame(50.0, $health->leafCompletionPercentage);
    }

    public function test_raw_completion_and_estimates_are_unchanged_alongside_new_indicators(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $done = $this->createIssue($project, $statuses, 'done', 'Done');
        SetIssueEstimate::run($done, 3.0);
        $this->createIssue($project, $statuses, 'backlog', 'Open');

        $health = GetProjectHealth::run($project);

        // Raw count untouched: 1 done over 2 issues. Estimated hours stay
        // open-only: the 3 h estimated on the done issue is not consumed.
        $this->assertSame(50.0, $health->completionPercentage);
        $this->assertSame(0.0, $health->estimatedHours);
    }

    public function test_handle_for_projects_returns_health_for_all_projects(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $this->createIssue($project, $statuses, 'done');

        $project2 = CreateProject::run($workspace, $owner, ['name' => 'Empty project']);

        $projects = $workspace->projects()->get()->all();
        $healthMap = app(GetProjectHealth::class)->handleForProjects($projects);

        $this->assertCount(2, $healthMap);
        $this->assertArrayHasKey($project->id, $healthMap);
        $this->assertArrayHasKey($project2->id, $healthMap);
        $this->assertSame(1, $healthMap[$project->id]->totalIssues);
        $this->assertSame(0, $healthMap[$project2->id]->totalIssues);
    }

    // ── Tests target_date CRUD ──────────────────────────────────────

    public function test_target_date_can_be_set_on_create(): void
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $this->actingAs($owner)
            ->post('/projects', [
                'name' => 'With target',
                'target_date' => '2026-12-31',
            ])
            ->assertRedirect(route('projects.index'));

        $this->assertDatabaseHas('projects', [
            'name' => 'With target',
        ]);

        $project = Project::where('name', 'With target')->firstOrFail();
        $this->assertSame('2026-12-31', $project->target_date->toDateString());
    }

    public function test_target_date_can_be_updated(): void
    {
        [$owner, $workspace, $project] = $this->setupProjectWithStatuses();

        $this->actingAs($owner)
            ->patch("/projects/{$project->id}", [
                'name' => $project->name,
                'target_date' => '2027-06-15',
            ])
            ->assertRedirect(route('projects.index'));

        $this->assertSame('2027-06-15', $project->fresh()->target_date->toDateString());
    }

    public function test_target_date_can_be_cleared(): void
    {
        [$owner, $workspace, $project] = $this->setupProjectWithStatuses();

        $project->update(['target_date' => '2026-12-31']);

        $this->actingAs($owner)
            ->patch("/projects/{$project->id}", [
                'name' => $project->name,
                'target_date' => null,
            ])
            ->assertRedirect(route('projects.index'));

        $this->assertNull($project->fresh()->target_date);
    }

    public function test_invalid_target_date_is_rejected(): void
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $this->actingAs($owner)
            ->post('/projects', [
                'name' => 'Bad date',
                'target_date' => 'not-a-date',
            ])
            ->assertSessionHasErrors('target_date');
    }

    // ── Réglage workspace « parents = conteneurs » ──────────────────

    public function test_default_setting_keeps_parents_in_estimated_sums(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        // Off by default: the parent keeps its weight in the estimated
        // hours KPI and in the weighted completion denominator.
        $parent = $this->createIssue($project, $statuses, 'in_progress', 'Parent');
        SetIssueEstimate::run($parent, 10.0);
        $child = $this->createIssue($project, $statuses, 'backlog', 'Child');
        SetIssueEstimate::run($child, 4.0);
        SetIssueParent::run($child, $parent->id);

        $this->assertFalse($workspace->fresh()->parents_as_containers);

        $health = GetProjectHealth::run($project);

        $this->assertSame(14.0, $health->estimatedHours);
        $this->assertSame(0.0, $health->weightedCompletionPercentage);
    }

    public function test_enabled_setting_excludes_container_parents_from_estimated_hours_and_weighted_completion(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $parent = $this->createIssue($project, $statuses, 'in_progress', 'Parent');
        SetIssueEstimate::run($parent, 10.0);
        $child = $this->createIssue($project, $statuses, 'backlog', 'Child');
        SetIssueEstimate::run($child, 4.0);
        SetIssueParent::run($child, $parent->id);
        $leaf = $this->createIssue($project, $statuses, 'done', 'Leaf done');
        SetIssueEstimate::run($leaf, 6.0);

        $workspace->update(['parents_as_containers' => false]);

        // Off: parent counted everywhere — 14 h open, 6 done over 20 h.
        $health = GetProjectHealth::run($project);
        $this->assertSame(14.0, $health->estimatedHours);
        $this->assertSame(30.0, $health->weightedCompletionPercentage);

        $workspace->update(['parents_as_containers' => true]);

        // On: the container parent leaves the three estimated sums —
        // open hours 4 (child only), weighted 6 done over 10 h total.
        $health = GetProjectHealth::run($project->fresh());
        $this->assertSame(4.0, $health->estimatedHours);
        $this->assertSame(60.0, $health->weightedCompletionPercentage);
    }

    public function test_parent_with_unestimated_children_still_counts_when_enabled(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $parent = $this->createIssue($project, $statuses, 'in_progress', 'Parent');
        SetIssueEstimate::run($parent, 10.0);
        $child = $this->createIssue($project, $statuses, 'backlog', 'Child without estimate');
        SetIssueParent::run($child, $parent->id);

        $workspace->update(['parents_as_containers' => true]);

        $health = GetProjectHealth::run($project);

        // Children carry no estimate: the parent is not a container.
        $this->assertSame(10.0, $health->estimatedHours);
    }

    public function test_archived_estimated_children_do_not_make_parent_a_container(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $parent = $this->createIssue($project, $statuses, 'in_progress', 'Parent');
        SetIssueEstimate::run($parent, 10.0);
        $child = $this->createIssue($project, $statuses, 'backlog', 'Archived child');
        SetIssueEstimate::run($child, 4.0);
        SetIssueParent::run($child, $parent->id);
        $child->update(['archived_at' => now()]);

        $workspace->update(['parents_as_containers' => true]);

        $health = GetProjectHealth::run($project);

        // Archived children leave the tree: the parent stays a leaf.
        $this->assertSame(10.0, $health->estimatedHours);
    }

    public function test_raw_counts_and_leaf_completion_unchanged_when_enabled(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $parent = $this->createIssue($project, $statuses, 'done', 'Parent');
        $child = $this->createIssue($project, $statuses, 'done', 'Child');
        SetIssueEstimate::run($child, 4.0);
        SetIssueParent::run($child, $parent->id);
        $this->createIssue($project, $statuses, 'backlog', 'Leaf open');

        $workspace->update(['parents_as_containers' => true]);

        $health = GetProjectHealth::run($project);

        // Raw completion: 2 done over 3. Leaves: the parent is excluded
        // (it has a child), 1 done leaf over 2 → 50 %.
        $this->assertSame(66.7, $health->completionPercentage);
        $this->assertSame(50.0, $health->leafCompletionPercentage);
    }

    public function test_setting_applies_to_all_workspace_projects(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setupProjectWithStatuses();

        $project2 = CreateProject::run($workspace, $owner, ['name' => 'Second project']);

        foreach ([$project, $project2] as $p) {
            $parent = $this->createIssue($p, $statuses, 'in_progress', 'Parent');
            SetIssueEstimate::run($parent, 10.0);
            $child = $this->createIssue($p, $statuses, 'backlog', 'Child');
            SetIssueEstimate::run($child, 4.0);
            SetIssueParent::run($child, $parent->id);
        }

        $workspace->update(['parents_as_containers' => true]);

        $healthMap = app(GetProjectHealth::class)->handleForProjects(
            $workspace->projects()->get()->all(),
        );

        // The workspace-wide setting reaches every project through the
        // shared computation.
        $this->assertSame(4.0, $healthMap[$project->id]->estimatedHours);
        $this->assertSame(4.0, $healthMap[$project2->id]->estimatedHours);
    }
}
