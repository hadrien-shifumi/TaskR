<?php

namespace App\Actions\TimeTracking;

use App\Actions\Concerns\AuthorizesWorkspaceAccess;
use App\Actions\TimeTracking\Concerns\InteractsWithTimesheetWeek;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\TimeEntry;
use App\Models\User;
use App\Responders\TimeTracking\ProjectTeamTimePageResponder;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsController;
use Symfony\Component\HttpFoundation\Response;

class ShowProjectTeamTime
{
    use AsController;
    use AuthorizesWorkspaceAccess;
    use InteractsWithTimesheetWeek;

    public function authorize(): bool
    {
        if (! $this->currentUserCanUseWorkspace()) {
            return false;
        }

        $user = request()->user();
        $project = request()->route('project');

        if (! $user instanceof User || ! $project instanceof Project) {
            return false;
        }

        // Anti-probing order: an out-of-perimeter project fails like a
        // non-existent one (404) before the manager refusal (403) could
        // confirm its existence to a scoped account.
        app(WorkspaceContext::class)->abortUnlessProjectAccessible($user, $project);

        // Same visibility rule as the member activity view: managers only
        // (project owner/manager, or workspace owner).
        return $project->canManage($user);
    }

    /**
     * The manager's team view of a project's week: every author's entries
     * of the project, aggregated per ticket and per day, shareable through
     * the `week` and `author` URL parameters. Read-only by construction —
     * the payload only feeds the grid, the entries list and the filter.
     * A shared URL never fails: an unreadable or out-of-window week is
     * clamped onto the current week with a warning banner, and a
     * collaborator outside the team simply never filters anything.
     *
     * @return array{project: array{id: string, name: string}, members: list<array{id: int, name: string}>, authorId: int|null, weekStart: string, weekEnd: string, weekTotal: float, grid: list<array{issueId: string, issueTitle: string, days: array<string, float>, weekTotal: float}>, entries: list<array<string, mixed>>, warning?: string}
     */
    public function handle(Project $project, User $reader, ?string $week, ?int $authorId = null): array
    {
        // Trusted object runs re-check the perimeter: HTTP callers went
        // through authorize(), object runs (tests, tools) may not have.
        app(WorkspaceContext::class)->abortUnlessProjectAccessible($reader, $project);

        $weekStart = $this->parseWeekAnchor($week);
        $warning = null;

        if ($weekStart !== null && $this->weekOutOfBounds($weekStart)) {
            // Out of the retroactivity window: warn, show the current week.
            $weekStart = null;
            $warning = __('flash.time_entry.week_clamped');
        } elseif ($week !== null && $weekStart === null) {
            // An unreadable shared value never fails the page: warn.
            $warning = __('flash.time_entry.week_clamped');
        }

        $displayedStart = $weekStart ?? CarbonImmutable::today()->startOfWeek();

        $members = $this->teamMembers($project, $displayedStart, $displayedStart->endOfWeek());

        // A collaborator id outside the team is ignored, never an error:
        // the whole team's week comes back rather than an empty grid.
        if ($authorId !== null && ! in_array($authorId, array_column($members, 'id'), true)) {
            $authorId = null;
        }

        $payload = app(ShowWeekTimesheet::class)->handle(
            $reader,
            $weekStart?->toDateString(),
            $project->getKey(),
            $authorId,
        );

        $payload['project'] = ['id' => $project->id, 'name' => $project->name];
        $payload['members'] = $members;
        $payload['authorId'] = $authorId;

        if ($warning !== null) {
            $payload['warning'] = $warning;
        }

        return $payload;
    }

    public function asController(Request $request, Project $project, ProjectTeamTimePageResponder $responder): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $responder->toResponse($request, $this->handle(
            $project,
            $user,
            $request->query('week'),
            $this->sanitizeAuthor($request->query('author')),
        ));
    }

    /**
     * Normalize the collaborator filter read from the query string: a
     * positive integer, or null — anything else means "no filter". A
     * shared URL must never fail on the author param.
     */
    private function sanitizeAuthor(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^\d+$/', trim($value)) !== 1) {
            return null;
        }

        return max(1, (int) trim($value));
    }

    /**
     * The filter's source: the project roster plus anyone who logged time
     * on the project during the displayed week — a former member stays
     * isolable through the filter — sorted by name.
     *
     * @return list<array{id: int, name: string}>
     */
    private function teamMembers(Project $project, CarbonImmutable $weekStart, CarbonImmutable $weekEnd): array
    {
        $roster = $project->projectMembers()
            ->with('user:id,name')
            ->get()
            ->map(fn (ProjectMember $member): array => [
                'id' => (int) $member->user_id,
                'name' => $member->user->name,
            ]);

        $weekAuthorIds = TimeEntry::query()
            ->whereDate('worked_at', '>=', $weekStart->toDateString())
            ->whereDate('worked_at', '<=', $weekEnd->toDateString())
            ->whereHas('issue', fn (Builder $issue) => $issue->where('project_id', $project->getKey()))
            ->distinct()
            ->pluck('author_id');

        $extra = User::query()
            ->whereIn('id', $weekAuthorIds->diff($roster->pluck('id'))->values())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name]);

        return $roster
            ->toBase()
            ->merge($extra->toBase())
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
