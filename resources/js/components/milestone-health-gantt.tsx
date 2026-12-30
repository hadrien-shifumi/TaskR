import { cn } from 'cn';
import { useTranslation } from 'react-i18next';
import { todayString } from '@/components/milestone-badges';
import { formatDate } from '@/lib/format-date';
import type { MilestoneHealthRow } from '@/types';

const DAY_MS = 86_400_000;

/** UTC-midnight timestamp of a `Y-m-d` string — no timezone drift. */
function dayTimestamp(date: string): number {
    return Date.parse(`${date}T00:00:00Z`);
}

/** Bar tones per milestone status: the track carries the state color at
 *  low opacity, the real-percentage fill is solid. A dated milestone
 *  without tickets has no status — muted track, empty fill. */
const STATUS_TONES = {
    achieved: { track: 'bg-success/20', fill: 'bg-success' },
    missed: { track: 'bg-destructive/20', fill: 'bg-destructive' },
    upcoming: { track: 'bg-info/20', fill: 'bg-info' },
} as const;

const EMPTY_TONE = { track: 'bg-muted-foreground/15', fill: 'bg-muted-foreground' };

/**
 * Mini-Gantt of the milestone trajectory (manager view): one row per
 * dated milestone, a bar from the effective start (the milestone's own
 * start date, else the project creation date) to the target date,
 * filled to the real percentage, colored by status, under a single
 * "today" marker. Undated milestones stay in the table; the Gantt
 * hides itself when no milestone is dated.
 */
export function MilestoneHealthGantt({ rows }: { rows: MilestoneHealthRow[] }) {
    const { t } = useTranslation();

    const dated = rows.filter((row): row is MilestoneHealthRow & { targetDate: string } => row.targetDate !== null);

    if (dated.length === 0) {
        return null;
    }

    const starts = dated.map((row) => dayTimestamp(row.effectiveStartDate ?? row.targetDate));
    const targets = dated.map((row) => dayTimestamp(row.targetDate));

    // The domain spans every start and target; a single-day span stays one day wide.
    const domainStart = Math.min(...starts);
    const domainEnd = Math.max(...targets, ...starts);
    const span = Math.max(domainEnd - domainStart, DAY_MS);

    const fraction = (timestamp: number): number => Math.min(Math.max((timestamp - domainStart) / span, 0), 1);

    return (
        <div data-test="milestone-gantt" className="grid grid-cols-[minmax(5rem,9rem)_1fr] gap-x-3">
            <div className="flex flex-col gap-1.5">
                {dated.map((row) => (
                    <span key={row.id} title={row.title} className="flex h-6 items-center truncate text-xs font-medium">
                        {row.title}
                    </span>
                ))}
            </div>

            <div className="relative flex flex-col gap-1.5" data-test="milestone-gantt-tracks">
                {dated.map((row) => {
                    const start = dayTimestamp(row.effectiveStartDate ?? row.targetDate);
                    const target = dayTimestamp(row.targetDate);
                    const tone = row.status !== null ? STATUS_TONES[row.status] : EMPTY_TONE;

                    return (
                        <div key={row.id} className="relative h-6">
                            <div
                                data-test="milestone-gantt-bar"
                                data-milestone-id={row.id}
                                title={`${formatDate(row.effectiveStartDate)} → ${formatDate(row.targetDate)}`}
                                className={cn(
                                    'absolute top-1/2 h-3 -translate-y-1/2 overflow-hidden rounded-full',
                                    tone.track,
                                )}
                                style={{
                                    left: `${fraction(start) * 100}%`,
                                    width: `${Math.max(fraction(target) - fraction(start), 0) * 100}%`,
                                }}
                            >
                                <div
                                    data-test="milestone-gantt-fill"
                                    className={cn('h-full rounded-full', tone.fill)}
                                    style={{ width: `${row.realPercentage ?? 0}%` }}
                                />
                            </div>
                        </div>
                    );
                })}

                <div
                    data-test="milestone-gantt-today"
                    aria-hidden
                    title={t('projectHealth.milestones.ganttToday')}
                    className="absolute inset-y-0 w-0.5 -translate-x-1/2 rounded-full bg-muted-foreground/60"
                    style={{ left: `${fraction(dayTimestamp(todayString())) * 100}%` }}
                />
            </div>
        </div>
    );
}