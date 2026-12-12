<?php

namespace App\Actions\Projects;

use App\Enums\AuditEventType;
use App\Enums\StatusCategory;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Support\ProjectTrends;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Daily trend series of a project: how many issues were opened (created),
 * closed (moved to a done-category status) and moved (any status change)
 * per day over the selected window.
 *
 * Opened reads the issue creation dates — archived issues included, they
 * are historical facts. Closed and moved read the audit journal, which
 * only exists since it was introduced: those two series start at its
 * first journalled event.
 */
class GetProjectTrends
{
    use AsObject;

    /**
     * @param  '30'|'90'|'all'  $period
     */
    public function handle(Project $project, string $period = '30'): ProjectTrends
    {
        $workspaceId = app(WorkspaceContext::class)->id();
        $start = $this->windowStart($project, $period);
        $today = Carbon::today();

        // Opened: issue creation dates, archived included (historical facts).
        /** @var Collection<string, int> $createdPerDay */
        $createdPerDay = \DB::table('issues')
            ->where('issues.workspace_id', $workspaceId)
            ->where('issues.project_id', $project->id)
            ->where('issues.created_at', '>=', $start)
            ->selectRaw('DATE(issues.created_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(issues.created_at)')
            ->pluck('total', 'day')
            ->map(fn ($total) => (int) $total);

        // Closed & moved: the audit journal, grouped per day in SQL. It only
        // dates back to its introduction — events before that are simply
        // not readable. A closure is a move to a done-category status,
        // matched by name within the workspace.
        $journal = AuditEvent::query()
            ->where('audit_events.project_id', $project->id)
            ->where('audit_events.type', AuditEventType::IssueStatusChanged)
            ->where('audit_events.created_at', '>=', $start)
            ->where('audit_events.changes->status->after', '!=', '')
            ->toBase();

        $statusAfter = $journal->getGrammar()->wrap('audit_events.changes->status->after');

        $journalPerDay = $journal
            ->leftJoin('statuses', function (JoinClause $join) use ($statusAfter): void {
                $join->on('statuses.workspace_id', '=', 'audit_events.workspace_id')
                    ->on('statuses.name', '=', \DB::raw($statusAfter));
            })
            ->selectRaw('DATE(audit_events.created_at) as day, COUNT(*) as moved')
            ->selectRaw('SUM(CASE WHEN statuses.category = ? THEN 1 ELSE 0 END) as closed', [StatusCategory::Done->value])
            ->groupByRaw('DATE(audit_events.created_at)')
            ->get()
            ->keyBy('day');

        // One list entry per day of the window, ascending, zero-filled.
        $points = [];
        foreach ($this->dayBuckets($start, $today) as $day => $counts) {
            $points[] = [
                'date' => $day,
                'opened' => $createdPerDay->get($day, 0),
                'closed' => (int) ($journalPerDay->get($day)->closed ?? 0),
                'moved' => (int) ($journalPerDay->get($day)->moved ?? 0),
            ];
        }

        $journalSince = AuditEvent::query()
            ->where('project_id', $project->id)
            ->where('type', AuditEventType::IssueStatusChanged)
            ->min('created_at');

        return new ProjectTrends(
            period: $period,
            points: $points,
            journalSince: $journalSince !== null ? Carbon::parse($journalSince)->toDateString() : null,
        );
    }

    /**
     * First day of the window, zero-filled up to today.
     */
    private function windowStart(Project $project, string $period): CarbonInterface
    {
        if ($period === 'all') {
            return Carbon::parse($project->created_at)->startOfDay();
        }

        return Carbon::today()->subDays((int) $period - 1);
    }

    /**
     * Zero-filled day buckets from the window start to today.
     *
     * @return array<string, array{opened: int, closed: int, moved: int}>
     */
    private function dayBuckets(CarbonInterface $start, CarbonInterface $end): array
    {
        $buckets = [];
        for ($day = $start->copy(); $day->lte($end); $day = $day->addDay()) {
            $buckets[$day->toDateString()] = ['opened' => 0, 'closed' => 0, 'moved' => 0];
        }

        return $buckets;
    }
}
