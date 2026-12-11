<?php

namespace App\Actions\Projects;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Enums\StatusCategory;
use App\Models\Project;
use App\Models\User;
use App\Presenters\Issues\IssuePresenter;
use App\Presenters\Projects\ProjectPresenter;
use App\Responders\Projects\ProjectHealthResponder;
use App\Support\PersonWorkload;
use App\Support\ProjectHealth;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

class GetProjectHealth
{
    use AsController;
    use AsObject;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in(['30', '90', 'all'])],
        ];
    }

    /**
     * Compute health indicators for a single project.
     *
     * The scope guard only fires when a user is explicitly passed (HTTP
     * and MCP callers always do); internal computation calls (formula
     * tests, the projects page batch) pass no user and skip it.
     */
    public function handle(Project $project, ?User $user = null): ProjectHealth
    {
        if ($user instanceof User) {
            app(WorkspaceContext::class)->abortUnlessProjectAccessible($user, $project);
        }

        $aggregates = $this->aggregateForProjects([$project->id])[$project->id]
            ?? $this->emptyAggregates();

        return $this->buildHealth($project, $aggregates);
    }

    /**
     * Compute health indicators for all given projects in a single grouped pass.
     *
     * @param  array<int, Project>  $projects
     * @return array<string, ProjectHealth> Keyed by project id.
     */
    public function handleForProjects(array $projects): array
    {
        if ($projects === []) {
            return [];
        }

        $projectIds = array_map(fn (Project $project) => $project->id, $projects);
        $aggregates = $this->aggregateForProjects($projectIds);

        $health = [];
        foreach ($projects as $project) {
            $health[$project->id] = $this->buildHealth(
                $project,
                $aggregates[$project->id] ?? $this->emptyAggregates(),
            );
        }

        return $health;
    }

    public function asController(ActionRequest $request, Project $project, ProjectHealthResponder $responder): Response
    {
        $user = $request->user();

        // Out-of-scope projects fail exactly like non-existent ones.
        app(WorkspaceContext::class)->abortUnlessProjectAccessible($user, $project);

        // Global KPIs follow the project role (D13): the project owner,
        // its managers and the workspace owner see them. The workspace
        // role never restricts the project role (D7).
        $canSeeGlobalKpis = $user !== null && $project->canManage($user);

        $health = $canSeeGlobalKpis ? $this->handle($project, $user) : null;

        $myWorkload = $user !== null ? $this->computeWorkloadFor($project, $user) : null;

        $teamWorkload = $canSeeGlobalKpis
            ? $this->computeTeamWorkload($project)
            : null;

        // Trend charts share the global-KPI perimeter: a roster member
        // or guest never receives the series payload.
        $trends = $canSeeGlobalKpis
            ? app(GetProjectTrends::class)->handle($project, $request->validated('period') ?? '30')
            : null;

        // Per-milestone projection: same perimeter as the global KPIs.
        $milestoneHealth = $canSeeGlobalKpis
            ? app(GetMilestoneHealth::class)->handle($project)
            : null;

        return $responder->toResponse($request, [
            'project' => ProjectPresenter::summary($project),
            'health' => $health?->toArray(),
            'canSeeGlobalKpis' => $canSeeGlobalKpis,
            'trends' => $trends?->toArray(),
            'milestoneHealth' => $milestoneHealth?->toArray(),
            'myWorkload' => $myWorkload?->toArray(),
            'teamWorkload' => array_map(fn ($w) => $w->toArray(), $teamWorkload ?? []),
            'lateIssues' => $canSeeGlobalKpis ? $project->issues()
                ->unarchived()
                ->join('statuses', 'statuses.id', '=', 'issues.status_id')
                ->whereNotNull('issues.due_date')
                ->where('issues.due_date', '<', now()->toDateString())
                ->whereNotIn('statuses.category', StatusCategory::closedValues())
                ->orderBy('issues.due_date')
                ->get(['issues.id', 'issues.title', 'issues.priority', 'issues.due_date', 'statuses.name as statusName', 'statuses.category as statusCategory'])
                ->map(fn ($issue) => IssuePresenter::lateIssue($issue))
                ->all() : [],
        ]);
    }

    /**
     * Compute workload for a single user on a project.
     */
    public function computeWorkloadFor(Project $project, User $user): PersonWorkload
    {
        [$issueAggregates, $loggedAggregates] = $this->workloadAggregates($project, [$user->id]);

        return $this->buildWorkload($user, $issueAggregates, $loggedAggregates);
    }

    /**
     * Compute workload for all roster members of a project, in two
     * grouped aggregates over the whole roster instead of one batch of
     * queries per member.
     *
     * @return array<int, PersonWorkload>
     */
    private function computeTeamWorkload(Project $project): array
    {
        $roster = $project->projectMembers()
            ->with('user')
            ->orderBy('created_at')
            ->get();

        [$issueAggregates, $loggedAggregates] = $this->workloadAggregates($project);

        return $roster
            ->map(fn ($membership) => $this->buildWorkload($membership->user, $issueAggregates, $loggedAggregates))
            ->values()
            ->all();
    }

    /**
     * Per-assignee workload aggregates of a project, in two grouped
     * queries: issue counts and open estimates, then logged hours on open
     * work. Restricted to the given users when provided.
     *
     * @param  array<int, int>|null  $userIds
     * @return array{0: Collection<array-key, \stdClass>, 1: Collection<array-key, \stdClass>}
     */
    private function workloadAggregates(Project $project, ?array $userIds = null): array
    {
        $workspaceId = app(WorkspaceContext::class)->id();
        $openCategories = StatusCategory::openValues();

        $issueAggregates = \DB::table('issues')
            ->join('statuses', 'statuses.id', '=', 'issues.status_id')
            ->join('issue_assignees', 'issue_assignees.issue_id', '=', 'issues.id')
            ->where('issues.workspace_id', $workspaceId)
            ->where('issues.project_id', $project->id)
            ->whereNull('issues.archived_at')
            ->when($userIds !== null, fn (Builder $query) => $query->whereIn('issue_assignees.user_id', $userIds))
            ->groupBy('issue_assignees.user_id')
            ->selectRaw('issue_assignees.user_id as user_id')
            ->selectRaw('COUNT(*) as total_issues')
            ->selectRaw('SUM(CASE WHEN statuses.category IN (?, ?) THEN 1 ELSE 0 END) as open_issues', $openCategories)
            ->selectRaw('SUM(CASE WHEN statuses.category IN (?, ?) AND issues.due_date IS NOT NULL AND issues.due_date < ? THEN 1 ELSE 0 END) as overdue_issues', [
                ...$openCategories,
                now()->toDateString(),
            ])
            ->selectRaw('SUM(CASE WHEN statuses.category IN (?, ?) THEN COALESCE(issues.estimated_hours, 0) ELSE 0 END) as estimated_hours', $openCategories)
            ->get()
            ->keyBy('user_id');

        $loggedAggregates = \DB::table('time_entries')
            ->join('issues', 'issues.id', '=', 'time_entries.issue_id')
            ->join('issue_assignees', 'issue_assignees.issue_id', '=', 'issues.id')
            ->join('statuses', 'statuses.id', '=', 'issues.status_id')
            ->where('issues.workspace_id', $workspaceId)
            ->where('issues.project_id', $project->id)
            ->whereNull('issues.archived_at')
            ->whereIn('statuses.category', $openCategories)
            ->when($userIds !== null, fn (Builder $query) => $query->whereIn('issue_assignees.user_id', $userIds))
            ->groupBy('issue_assignees.user_id')
            ->selectRaw('issue_assignees.user_id as user_id')
            ->selectRaw('SUM(time_entries.hours) as logged_hours')
            ->get()
            ->keyBy('user_id');

        return [$issueAggregates, $loggedAggregates];
    }

    /**
     * @param  Collection<array-key, \stdClass>  $issueAggregates
     * @param  Collection<array-key, \stdClass>  $loggedAggregates
     */
    private function buildWorkload(User $user, Collection $issueAggregates, Collection $loggedAggregates): PersonWorkload
    {
        $issues = $issueAggregates->get($user->id);
        $logged = $loggedAggregates->get($user->id);

        return new PersonWorkload(
            userId: $user->id,
            userName: $user->name,
            openIssues: (int) ($issues->open_issues ?? 0),
            totalIssues: (int) ($issues->total_issues ?? 0),
            overdueIssues: (int) ($issues->overdue_issues ?? 0),
            estimatedHours: (float) ($issues->estimated_hours ?? 0),
            loggedHours: (float) ($logged->logged_hours ?? 0),
        );
    }

    /**
     * Run grouped aggregate queries for the given project ids.
     *
     * @param  array<int, string>  $projectIds
     * @return array<string, array<string, mixed>> Keyed by project id.
     */
    private function aggregateForProjects(array $projectIds): array
    {
        $workspaceId = app(WorkspaceContext::class)->id();

        // Workspace setting "parents as containers": when enabled, the
        // estimated-hours sums (open KPI and weighted completion) ignore
        // parents that carry at least one estimated, non-archived child —
        // the leaves carry the load, not the containers. Counts, leaf
        // completion and time entries stay untouched.
        $excludeContainers = (bool) app(WorkspaceContext::class)->get()?->parents_as_containers;

        // Parents owning at least one estimated, non-archived child.
        $containerExclusion = $excludeContainers
            ? ' AND NOT EXISTS (SELECT 1 FROM issues children WHERE children.parent_id = issues.id AND children.archived_at IS NULL AND children.estimated_hours IS NOT NULL)'
            : '';

        // Leaf issues: no non-archived child. Archived children are ignored
        // in the detection — a parent whose children are all archived stays
        // a leaf (a container, not a unit of progress).
        $isLeaf = 'NOT EXISTS (SELECT 1 FROM issues children WHERE children.parent_id = issues.id AND children.archived_at IS NULL)';

        // Every issue aggregate in a single grouped pass.
        $issueAggregates = $this->issuesBaseQuery($projectIds, $workspaceId)
            ->selectRaw('issues.project_id')
            ->selectRaw('SUM(CASE WHEN statuses.category = ? THEN 1 ELSE 0 END) AS cnt_backlog', [StatusCategory::Backlog->value])
            ->selectRaw('SUM(CASE WHEN statuses.category = ? THEN 1 ELSE 0 END) AS cnt_in_progress', [StatusCategory::InProgress->value])
            ->selectRaw('SUM(CASE WHEN statuses.category = ? THEN 1 ELSE 0 END) AS cnt_done', [StatusCategory::Done->value])
            ->selectRaw('SUM(CASE WHEN statuses.category = ? THEN 1 ELSE 0 END) AS cnt_cancelled', [StatusCategory::Cancelled->value])
            ->selectRaw('COUNT(*) AS total_issues')
            ->selectRaw('SUM(CASE WHEN issues.due_date IS NOT NULL AND issues.due_date < ? AND statuses.category NOT IN (?, ?) THEN 1 ELSE 0 END) AS overdue_issues', [
                now()->toDateString(),
                ...StatusCategory::closedValues(),
            ])
            // Estimated hours over open issues (backlog + in_progress):
            // estimates of done/cancelled issues are no longer objectives.
            ->selectRaw("COALESCE(SUM(CASE WHEN statuses.category IN (?, ?){$containerExclusion} THEN issues.estimated_hours END), 0) AS estimated_hours", StatusCategory::openValues())
            // Weighted completion: estimated hours over ALL estimated issues
            // (done included — an issue estimated then finished still weighs).
            ->selectRaw("COALESCE(SUM(CASE WHEN issues.estimated_hours IS NOT NULL{$containerExclusion} THEN issues.estimated_hours END), 0) AS estimated_hours_all")
            ->selectRaw("COALESCE(SUM(CASE WHEN statuses.category = ?{$containerExclusion} THEN issues.estimated_hours END), 0) AS estimated_hours_done", [StatusCategory::Done->value])
            ->selectRaw("SUM(CASE WHEN {$isLeaf} THEN 1 ELSE 0 END) AS leaf_total_issues")
            ->selectRaw("SUM(CASE WHEN statuses.category = ? AND {$isLeaf} THEN 1 ELSE 0 END) AS leaf_done_issues", [StatusCategory::Done->value])
            ->groupBy('issues.project_id')
            ->get()
            ->keyBy('project_id');

        // Sum logged hours over open issues (backlog + in_progress) per project.
        $logged = \DB::table('time_entries')
            ->join('issues', 'issues.id', '=', 'time_entries.issue_id')
            ->join('statuses', 'statuses.id', '=', 'issues.status_id')
            ->whereNull('issues.archived_at')
            ->where('time_entries.workspace_id', $workspaceId)
            ->whereIn('issues.project_id', $projectIds)
            ->whereIn('statuses.category', StatusCategory::openValues())
            ->selectRaw('issues.project_id, COALESCE(SUM(time_entries.hours), 0) AS logged_hours')
            ->groupBy('issues.project_id')
            ->get()
            ->keyBy('project_id');

        $result = [];
        foreach ($projectIds as $projectId) {
            $counts = $issueAggregates->get($projectId);
            $log = $logged->get($projectId);

            $result[$projectId] = [
                'backlog' => (int) ($counts->cnt_backlog ?? 0),
                'in_progress' => (int) ($counts->cnt_in_progress ?? 0),
                'done' => (int) ($counts->cnt_done ?? 0),
                'cancelled' => (int) ($counts->cnt_cancelled ?? 0),
                'total_issues' => (int) ($counts->total_issues ?? 0),
                'overdue_issues' => (int) ($counts->overdue_issues ?? 0),
                'estimated_hours' => (float) ($counts->estimated_hours ?? 0),
                'logged_hours' => (float) ($log->logged_hours ?? 0),
                'estimated_hours_all' => (float) ($counts->estimated_hours_all ?? 0),
                'estimated_hours_done' => (float) ($counts->estimated_hours_done ?? 0),
                'leaf_total_issues' => (int) ($counts->leaf_total_issues ?? 0),
                'leaf_done_issues' => (int) ($counts->leaf_done_issues ?? 0),
            ];
        }

        return $result;
    }

    /**
     * Base query for issue aggregates: issues joined with statuses, scoped to projects.
     *
     * @param  array<int, string>  $projectIds
     */
    private function issuesBaseQuery(array $projectIds, ?string $workspaceId): Builder
    {
        return \DB::table('issues')
            ->join('statuses', 'statuses.id', '=', 'issues.status_id')
            ->where('issues.workspace_id', $workspaceId)
            ->whereNull('issues.archived_at')
            ->whereIn('issues.project_id', $projectIds);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyAggregates(): array
    {
        return [
            'backlog' => 0,
            'in_progress' => 0,
            'done' => 0,
            'cancelled' => 0,
            'total_issues' => 0,
            'overdue_issues' => 0,
            'estimated_hours' => 0.0,
            'logged_hours' => 0.0,
            'estimated_hours_all' => 0.0,
            'estimated_hours_done' => 0.0,
            'leaf_total_issues' => 0,
            'leaf_done_issues' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $aggregates
     */
    private function buildHealth(Project $project, array $aggregates): ProjectHealth
    {
        $totalIssues = $aggregates['total_issues'];

        // Maquette rule (project-health): "12 done + 1 cancelled sur 17" →
        // 71 %. Cancelled issues count in the total but never as done.
        $completionPercentage = $totalIssues > 0
            ? round($aggregates['done'] / $totalIssues * 100, 1)
            : null;

        $estimatedHours = $aggregates['estimated_hours'];
        $loggedHours = $aggregates['logged_hours'];

        $consumptionRatio = $estimatedHours > 0
            ? round($loggedHours / $estimatedHours * 100, 1)
            : null;

        // Weighted completion: estimated hours of done issues over the
        // estimated hours of ALL estimated issues (cancelled included —
        // they carry an estimate but never count as done). Absent when
        // no issue carries an estimate: no misleading "0 %".
        $estimatedAll = $aggregates['estimated_hours_all'];
        $estimatedDone = $aggregates['estimated_hours_done'];

        $weightedCompletionPercentage = $estimatedAll > 0.0
            ? round($estimatedDone / $estimatedAll * 100, 1)
            : null;

        // Leaf completion: issues without children only — parents are
        // containers, not units of progress. Same cancelled rule as the
        // raw count: denominator, never numerator.
        $leafTotal = $aggregates['leaf_total_issues'];
        $leafDone = $aggregates['leaf_done_issues'];

        $leafCompletionPercentage = $leafTotal > 0
            ? round($leafDone / $leafTotal * 100, 1)
            : null;

        // Projection: only when target_date is set.
        $expectedPercentage = null;
        $status = null;

        if ($project->target_date !== null) {
            $expectedPercentage = $this->computeExpectedPercentage($project);
            $status = $this->computeStatus($project, $completionPercentage, $expectedPercentage);
        }

        return new ProjectHealth(
            issuesByCategory: [
                'backlog' => $aggregates['backlog'],
                'in_progress' => $aggregates['in_progress'],
                'done' => $aggregates['done'],
                'cancelled' => $aggregates['cancelled'],
            ],
            totalIssues: $totalIssues,
            completionPercentage: $completionPercentage,
            overdueIssues: $aggregates['overdue_issues'],
            estimatedHours: $estimatedHours,
            loggedHours: $loggedHours,
            consumptionRatio: $consumptionRatio,
            expectedPercentage: $expectedPercentage,
            status: $status,
            targetDate: $project->target_date?->toDateString(),
            weightedCompletionPercentage: $weightedCompletionPercentage,
            leafCompletionPercentage: $leafCompletionPercentage,
        );
    }

    /**
     * ADR-3 formula: attendu = clamp((aujourdhui - created_at) / (target_date - created_at), 0, 1)
     */
    private function computeExpectedPercentage(Project $project): float
    {
        if ($project->target_date === null || $project->created_at === null) {
            return 0.0;
        }

        $createdAt = Carbon::parse($project->created_at)->startOfDay();
        $targetDate = Carbon::parse($project->target_date)->startOfDay();
        $today = now()->startOfDay();

        $totalDays = $createdAt->diffInDays($targetDate);

        if ($totalDays <= 0) {
            // target_date <= created_at: expected = 1 immediately (clamp).
            return 100.0;
        }

        $elapsedDays = $createdAt->diffInDays($today);
        $ratio = $elapsedDays / $totalDays;

        // Clamp to [0, 1].
        $ratio = max(0.0, min(1.0, $ratio));

        return round($ratio * 100, 1);
    }

    /**
     * ADR-3 status:
     * - late: target_date passed AND completion < 100%
     * - at-risk: completion < expected
     * - ok: otherwise
     *
     * Project without issues: status = ok.
     */
    private function computeStatus(Project $project, ?float $completionPercentage, float $expectedPercentage): string
    {
        // No issues: ok by convention.
        if ($completionPercentage === null) {
            return 'ok';
        }

        // Late: target_date is in the past and not 100% complete.
        if ($project->target_date !== null && now()->startOfDay()->gt(Carbon::parse($project->target_date)->startOfDay())) {
            if ($completionPercentage < 100.0) {
                return 'late';
            }

            return 'ok';
        }

        // At-risk: behind expected pace.
        if ($completionPercentage < $expectedPercentage) {
            return 'at-risk';
        }

        return 'ok';
    }
}
