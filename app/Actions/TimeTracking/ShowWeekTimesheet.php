<?php

namespace App\Actions\TimeTracking;

use App\Actions\TimeTracking\Concerns\InteractsWithTimesheetWeek;
use App\Models\TimeEntry;
use App\Models\User;
use App\Presenters\TimeTracking\TimeEntryPresenter;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsController;
use Lorisleiva\Actions\Concerns\AsObject;

class ShowWeekTimesheet
{
    use AsController;
    use AsObject;
    use InteractsWithTimesheetWeek;

    /**
     * The payload shared by the JSON feed, the "My time" page and the
     * manager's team view: the entries of the requested week (default:
     * the current week), aggregated per ticket and per day, plus the raw
     * entries. A guest reads its perimeter only, exactly like the export.
     * The retroactivity window applies: a week beyond it fails
     * validation, while an unreadable date simply falls back to the
     * current week.
     *
     * Without a project id this is the personal week: the reader's own
     * entries, within their project scope — the historical behavior.
     * With a project id (the team view) the week covers every author of
     * that project, narrowed to the selected collaborator when one is
     * given; the project filter always applies server-side.
     *
     * @return array{weekStart: string, weekEnd: string, weekTotal: float, grid: list<array{issueId: string, issueTitle: string, days: array<string, float>, weekTotal: float}>, entries: list<array<string, mixed>>}
     */
    public function handle(User $reader, ?string $week, ?string $projectId = null, ?int $authorId = null): array
    {
        $weekStart = $this->parseWeekAnchor($week) ?? CarbonImmutable::today()->startOfWeek();
        $this->abortIfWeekOutOfBounds($weekStart);
        $weekEnd = $weekStart->endOfWeek();

        $entries = $this->authorEntries($reader, $weekStart, $weekEnd, $projectId, $authorId);

        return [
            'weekStart' => $weekStart->toDateString(),
            'weekEnd' => $weekEnd->toDateString(),
            'weekTotal' => (float) $entries->sum('hours'),
            'grid' => $this->grid($entries),
            'entries' => $entries
                ->map(fn (TimeEntry $entry) => TimeEntryPresenter::weekEntry($entry))
                ->values()
                ->all(),
        ];
    }

    public function asController(Request $request): JsonResponse
    {
        app(WorkspaceContext::class)->getOrFail();

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json($this->handle($user, $request->query('week')));
    }

    /**
     * The entries of the week: the reader's own ones by default, or the
     * whole team of a project (with an optional collaborator narrowing)
     * when the team view asks for it — always within the reader's project
     * scope, which no caller can widen.
     *
     * @return Collection<int, TimeEntry>
     */
    private function authorEntries(User $reader, CarbonImmutable $weekStart, CarbonImmutable $weekEnd, ?string $projectId = null, ?int $authorId = null): Collection
    {
        // A project id is always validated against the reader's scope by
        // the calling surface first, so it narrows the query, never widens it.
        $projectIds = $projectId !== null
            ? [$projectId]
            : app(WorkspaceContext::class)->accessibleProjectIds($reader);

        return TimeEntry::query()
            // Personal mode (no project): the reader's own entries. Team
            // mode: every author, narrowed to the selected collaborator.
            ->when(
                $projectId === null,
                fn (Builder $entries) => $entries->where('author_id', $reader->getKey()),
                fn (Builder $entries) => $entries->when(
                    $authorId !== null,
                    fn (Builder $entries) => $entries->where('author_id', $authorId),
                ),
            )
            ->when($projectIds !== null, fn (Builder $entries) => $entries->whereHas(
                'issue',
                fn (Builder $issue) => $issue->whereIn('project_id', $projectIds),
            ))
            // The ticket reference and the author's name ride the
            // presentation (grid rows, list view) — one eager load, never
            // a query per entry.
            ->with(['issue:id,title', 'author:id,name'])
            // Date-level comparison: the bounds are `Y-m-d` days, while the
            // stored column carries a time part on some drivers (sqlite) —
            // a bare string comparison would exclude the bound day itself.
            ->whereDate('worked_at', '>=', $weekStart->toDateString())
            ->whereDate('worked_at', '<=', $weekEnd->toDateString())
            ->orderBy('worked_at')
            ->orderBy('issue_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * The grid: one row per ticket, the hours summed per day of the week
     * and over the whole week.
     *
     * @param  Collection<int, TimeEntry>  $entries
     * @return list<array{issueId: string, issueTitle: string, days: array<string, float>, weekTotal: float}>
     */
    private function grid(Collection $entries): array
    {
        return $entries
            ->groupBy('issue_id')
            ->map(fn (Collection $issueEntries): array => [
                'issueId' => $issueEntries->first()->issue_id,
                'issueTitle' => $issueEntries->first()->issue->title ?? '',
                'days' => $issueEntries
                    ->groupBy(fn (TimeEntry $entry): string => $entry->worked_at->toDateString())
                    ->map(fn (Collection $dayEntries): float => (float) $dayEntries->sum('hours'))
                    ->all(),
                'weekTotal' => (float) $issueEntries->sum('hours'),
            ])
            ->values()
            ->all();
    }
}
