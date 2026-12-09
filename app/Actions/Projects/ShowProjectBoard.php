<?php

namespace App\Actions\Projects;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Actions\Issues\LoadActiveDescendants;
use App\Actions\Issues\LoadIssueKnowledgePages;
use App\Actions\Issues\ShowIssuePage;
use App\Enums\StatusCategory;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Presenters\Issues\IssuePresenter;
use App\Presenters\Labels\LabelPresenter;
use App\Presenters\Milestones\MilestonePresenter;
use App\Presenters\Projects\ProjectMemberPresenter;
use App\Presenters\Projects\ProjectPresenter;
use App\Presenters\Templates\TemplatePresenter;
use App\Responders\Projects\ProjectBoardResponder;
use App\Support\IssueFilterSanitizer;
use App\Support\IssueSearch;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

class ShowProjectBoard
{
    use AsController;
    use AsObject;
    use AuthorizesWorkspaceAccess;

    public function authorize(): bool
    {
        return $this->currentUserCanUseWorkspace();
    }

    /**
     * Present the kanban board of a project: one column per workspace status
     * (in workspace order, even when empty), each carrying its issues.
     * With $parentsOnly, subtasks are hidden for a macro view of the project.
     * With $assigneeId, only issues assigned to that user are shown. With
     * $search, only issues whose title or identifier match are shown. The
     * unfiltered project total rides along for the "visible / total" counter.
     *
     * @param  array{assignee?: string|null, q?: string|null}  $filters
     * @return array{project: array<string, mixed>, health: array<string, mixed>, columns: array<int, array<string, mixed>>, parentsOnly: bool, filters: array<string, string>, totalUnfiltered: int, projectPeople: array<int, array<string, mixed>>, currentUserId: int|null, labels: array<int, mixed>, members: array<int, mixed>, milestones: array<int, array{id: string, title: string}>, templates: array<int, mixed>}
     */
    public function handle(Project $project, bool $parentsOnly = false, array $filters = [], ?User $user = null): array
    {
        // Out-of-scope projects fail exactly like non-existent ones.
        // Without an explicit user this is a trusted internal object run:
        // HTTP and MCP callers always pass the actor.
        app(WorkspaceContext::class)->abortUnlessProjectAccessible($user, $project);

        $workspace = app(WorkspaceContext::class)->getOrFail();

        $assigneeId = ! empty($filters['assignee']) ? (int) $filters['assignee'] : null;
        $search = isset($filters['q']) && $filters['q'] !== '' ? $filters['q'] : null;

        $baseQuery = $project->issues()
            ->unarchived()
            ->with(['assignees', 'blockedBy.status'])
            ->with(['knowledgePages' => LoadIssueKnowledgePages::cardConstraint($user)])
            // The reopened-child signal: a scalar EXISTS subquery, never a
            // per-card query (same constraint as ListIssues).
            ->withExists([
                'children' => fn (Builder $query) => $query
                    ->whereNull('archived_at')
                    ->whereHas('status', fn (Builder $status) => $status->whereNotIn('category', [
                        StatusCategory::Done,
                        StatusCategory::Cancelled,
                    ])),
            ]);

        // Scope-wide count, before any filter: the board shows it next to
        // the filtered counter ("visible / total").
        $totalUnfiltered = (clone $baseQuery)->toBase()->count();

        $issues = $baseQuery
            ->when($parentsOnly, fn ($query) => $query->whereNull('parent_id'))
            ->when($assigneeId !== null, fn (Builder $query) => $query->whereHas('assignees', fn (Builder $q) => $q->where('users.id', $assigneeId)))
            ->when($search !== null, fn (Builder $query) => IssueSearch::apply($query, $search))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // The active-descendant summary rides every card: the board needs it
        // to offer the cascade before a parent moves. The parentsOnly filter
        // hides the children from the columns, not from this summary — the
        // loader walks the whole tree from the fetched issues.
        $descendants = app(LoadActiveDescendants::class)->run($issues, $user);

        $issues = $issues
            ->groupBy('status_id');

        // People on the project = roster ∪ users already assigned to issues of the project.
        $projectPeople = $this->computeProjectPeople($project);

        return [
            'project' => ProjectPresenter::summary($project),
            // Health feeds the pagebar badge and the projection meta.
            'health' => GetProjectHealth::run($project, $user)->toArray(),
            // Write affordances (create, drag-move) follow the roster
            // role: a project guest reads the board but never writes.
            'canContribute' => $user !== null && $project->isContributor($user),
            'parentsOnly' => $parentsOnly,
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'totalUnfiltered' => $totalUnfiltered,
            'projectPeople' => $projectPeople,
            'currentUserId' => $user?->id,
            // Creation options for the board's full issue dialog (mirrors ShowIssuesPage).
            'labels' => $workspace->labels()->orderBy('name')->get()->map(fn ($label) => LabelPresenter::present($label))->all(),
            // Assignee candidates = the project roster only: creation
            // rejects anyone else, so the dialog never offers a name the
            // server would refuse.
            'members' => $project->members()->orderBy('name')->get()->map(fn ($member) => ProjectMemberPresenter::person($member))->all(),
            'milestones' => $project->milestones()
                ->orderBy('title')
                ->get()
                ->map(fn ($milestone) => MilestonePresenter::option($milestone))
                ->values()
                ->all(),
            'templates' => $workspace->issueTemplates()
                ->with('labels')
                ->get()
                ->map(fn ($template) => TemplatePresenter::present($template))
                ->all(),
            'columns' => $workspace->cachedStatuses()
                ->map(fn ($status) => [
                    'id' => $status->id,
                    'name' => $status->name,
                    'category' => $status->category->value,
                    'issuesCount' => $issues->get($status->id)?->count() ?? 0,
                    'issues' => ($issues->get($status->id) ?? collect())
                        ->map(fn (Issue $issue) => IssuePresenter::boardCard($issue, $descendants))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    public function asController(Request $request, Project $project, ProjectBoardResponder $responder): Response
    {
        $data = $this->handle(
            $project,
            $request->boolean('parents'),
            [
                'assignee' => IssueFilterSanitizer::positiveInt($request->query('assignee')),
                'q' => IssueFilterSanitizer::search($request->query('q')),
            ],
            $request->user(),
        );

        // A `?issue=` param opens the issue detail in the board's modal: the
        // payload mirrors ShowIssuePage's so the modal reuses the fiche
        // component. Accessibility (guest perimeter, cross-workspace) is
        // enforced by ShowIssuePage itself; unknown ids 404 like any other
        // issue surface.
        $issueId = $request->query('issue');
        $data['issueDetail'] = is_string($issueId) && $issueId !== ''
            ? ShowIssuePage::run(app(WorkspaceContext::class)->getOrFail(), Issue::findOrFail($issueId), $request->user())
            : null;

        return $responder->toResponse($request, $data);
    }

    /**
     * Compute the list of people on the project: roster members ∪ users
     * already assigned to at least one issue of the project.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function computeProjectPeople(Project $project): array
    {
        // Roster user IDs
        $rosterUserIds = $project->projectMembers()->pluck('user_id')->all();

        // Assignee user IDs (from issue_assignees)
        $assigneeUserIds = \DB::table('issue_assignees')
            ->join('issues', 'issues.id', '=', 'issue_assignees.issue_id')
            ->where('issues.project_id', $project->id)
            ->distinct()
            ->pluck('issue_assignees.user_id')
            ->all();

        $allUserIds = array_unique(array_merge($rosterUserIds, $assigneeUserIds));

        if ($allUserIds === []) {
            return [];
        }

        return \DB::table('users')
            ->whereIn('id', $allUserIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($user) => ProjectMemberPresenter::person($user))
            ->all();
    }
}
