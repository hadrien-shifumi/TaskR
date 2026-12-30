import { useTranslation } from 'react-i18next';
import { PIE_SERIES } from '@/components/tickets-by-type-pane';
import type { MilestoneHealthRow } from '@/types';

/** Ticket count behind each stacked segment, keyed by the PIE_SERIES
 *  keys. Cancelled tickets stay out of the stack entirely. */
const SEGMENT_COUNTS = {
    backlog: (row: MilestoneHealthRow): number => row.backlogIssues,
    in_progress: (row: MilestoneHealthRow): number => row.inProgressIssues,
    done: (row: MilestoneHealthRow): number => row.doneIssues,
} as const;

/**
 * Stacked progress per milestone (manager view): one horizontal bar per
 * milestone carrying tickets, segmented done / in progress / backlog
 * (cancelled excluded) — each segment as long as its share of the
 * tickets, colored with the categories' established colors, and
 * carrying its count. The ticket distribution the trajectory table
 * leaves line by line. Milestones without visible tickets carry no
 * bar; the block hides itself when none has.
 */
export function MilestoneHealthProgress({ rows }: { rows: MilestoneHealthRow[] }) {
    const { t } = useTranslation();

    const stacked = rows
        .map((row) => {
            const segments = PIE_SERIES.map((series) => ({
                key: series.key,
                label: t(series.label),
                color: series.color,
                count: SEGMENT_COUNTS[series.key](row),
            })).filter((segment) => segment.count > 0);

            return { row, segments, total: segments.reduce((sum, segment) => sum + segment.count, 0) };
        })
        .filter((entry) => entry.total > 0);

    if (stacked.length === 0) {
        return null;
    }

    return (
        <div data-test="milestone-health-progress" className="grid gap-2.5">
            <h3 className="text-sm font-medium">{t('projectHealth.milestones.progressTitle')}</h3>

            <div className="grid gap-2">
                {stacked.map(({ row, segments, total }) => (
                    <div key={row.id} className="grid grid-cols-[minmax(5rem,9rem)_1fr] items-center gap-x-3">
                        <span title={row.title} className="truncate text-xs font-medium">
                            {row.title}
                        </span>

                        <div
                            data-test="milestone-progress-bar"
                            data-milestone-id={row.id}
                            className="flex h-5 overflow-hidden rounded-full bg-secondary"
                        >
                            {segments.map((segment) => (
                                <div
                                    key={segment.key}
                                    data-test="milestone-progress-segment"
                                    data-category={segment.key}
                                    className="flex h-full flex-none items-center justify-center"
                                    style={{
                                        width: `${(segment.count / total) * 100}%`,
                                        backgroundColor: segment.color,
                                    }}
                                >
                                    <span className="font-mono text-[10px] leading-none text-primary-foreground tabular-nums">
                                        {segment.count}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}