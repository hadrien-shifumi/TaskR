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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
     * With $assigneeId, only issues assigned to that user are shown. With
     * $search, only issues whose title or identifier match are shown. The
     * `group` filter is a presentation mode (swimlanes by parent) echoed
     * back to the page; it never hides a card. The unfiltered project
     * total rides along for the "visible / total" counter.
     *
     * @param  array{assignee?: string|null, q?: string|null, group?: string|null}  $filters
     * @return array{project: array<string, mixed>, health: array<string, mixed>, columns: array<int, array<string, mixed>>, filters: array<string, string>, totalUnfiltered: int, projectPeople: array<int, array<string, mixed>>, currentUserId: int|null, labels: array<int, mixed>, members: array<int, mixed>, milestones: array<int, array{id: string, title: string}>, templates: array<int, mixed>}
     */
    public function handle(Project $project, array $filters = [], ?User $user = null): array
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
            ])
            // Children progress of parent cards ("1/2"): cancelled children
            // leave the scope, done ones count as achieved.
            ->withCount([
                'children as children_total_count' => fn (Builder $query) => $query
                    ->whereNull('archived_at')
                    ->whereHas('status', fn (Builder $status) => $status->where('category', '!=', StatusCategory::Cancelled)),
                'children as children_done_count' => fn (Builder $query) => $query
                    ->whereNull('archived_at')
                    ->whereHas('status', fn (Builder $status) => $status->where('category', StatusCategory::Done)),
            ]);

        // Scope-wide count, before any filter: the board shows it next to
        // the filtered counter ("visible / total").
        $totalUnfiltered = (clone $baseQuery)->toBase()->count();

        $issues = $baseQuery
            ->when($assigneeId !== null, fn (Builder $query) => $query->whereHas('assignees', fn (Builder $q) => $q->where('users.id', $assigneeId)))
            ->when($search !== null, fn (Builder $query) => IssueSearch::apply($query, $search))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // The active-descendant summary rides every card: the board needs it
        // to offer the cascade before a parent moves.
        $descendants = app(LoadActiveDescendants::class)->run($issues, $user);

        $lineages = $this->lineages($issues);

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
                        ->map(fn (Issue $issue) => IssuePresenter::boardCard($issue, $descendants, $lineages[$issue->id] ?? null))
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
            [
                'assignee' => IssueFilterSanitizer::positiveInt($request->query('assignee')),
                'q' => IssueFilterSanitizer::search($request->query('q')),
                'group' => $request->query('group') === 'parent' ? 'parent' : null,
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
     * Direct parent and top-level ancestor of every board issue, resolved
     * level by level with one query per tree depth (never per card).
     * Depth-guarded to survive a pre-existing cycle.
     *
     * @param  EloquentCollection<int, Issue>  $issues
     * @return array<string, array{parent: array{id: string, title: string}|null, root: array{id: string, title: string}|null}>
     */
    private function lineages(EloquentCollection $issues): array
    {
        /** @var array<string, array{parent_id: string|null, title: string}> $known */
        $known = [];
        foreach ($issues as $issue) {
            $known[$issue->id] = ['parent_id' => $issue->parent_id, 'title' => $issue->title];
        }

        $depth = 0;
        do {
            $missing = collect($known)
                ->pluck('parent_id')
                ->filter(fn (?string $id) => $id !== null && ! isset($known[$id]))
                ->unique()
                ->values()
                ->all();

            if ($missing !== []) {
                Issue::query()
                    ->whereIn('id', $missing)
                    ->get(['id', 'parent_id', 'title'])
                    ->each(function (Issue $ancestor) use (&$known) {
                        $known[$ancestor->id] = ['parent_id' => $ancestor->parent_id, 'title' => $ancestor->title];
                    });
            }

            $depth++;
        } while ($missing !== [] && $depth < 20);

        $lineages = [];
        foreach ($issues as $issue) {
            if ($issue->parent_id === null || ! isset($known[$issue->parent_id])) {
                $lineages[$issue->id] = ['parent' => null, 'root' => null];

                continue;
            }

            $rootId = $issue->parent_id;
            $visited = [$issue->id];
            while (($next = $known[$rootId]['parent_id'] ?? null) !== null
                && isset($known[$next])
                && ! in_array($next, $visited, true)
                && count($visited) < 20) {
                $visited[] = $rootId;
                $rootId = $next;
            }

            $lineages[$issue->id] = [
                'parent' => ['id' => $issue->parent_id, 'title' => $known[$issue->parent_id]['title']],
                'root' => ['id' => $rootId, 'title' => $known[$rootId]['title']],
            ];
        }

        return $lineages;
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
