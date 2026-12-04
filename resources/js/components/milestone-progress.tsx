import { cn } from 'cn';
import { useTranslation } from 'react-i18next';
import type { MilestoneCard } from '@/types';

/**
 * Issue progression of a milestone: a three-segment gauge — done
 * (green), cancelled (yellow), the rest of the track (gray) — and
 * the counter "done / total issues" followed by the cancelled tally
 * when there is one. The done fill turns destructive while the
 * milestone is overdue, like the single-fill bar it replaces; with
 * no cancelled issue the gauge keeps its rounded single fill.
 */
export function MilestoneProgress({
    milestone,
    overdue = false,
    className,
    gaugeClassName,
}: {
    milestone: Pick<MilestoneCard, 'totalIssues' | 'doneIssues' | 'cancelledIssues'>;
    /** Overdue milestone: the done fill turns destructive. */
    overdue?: boolean;
    className?: string;
    gaugeClassName?: string;
}) {
    const { t } = useTranslation();

    const { totalIssues: total, doneIssues: done, cancelledIssues: cancelled } = milestone;
    const donePercent = total > 0 ? (done / total) * 100 : 0;
    const cancelledPercent = total > 0 ? (cancelled / total) * 100 : 0;

    return (
        <span data-test="milestone-progress" className={cn('flex items-center gap-3', className)}>
            <span className={cn('flex h-1.5 overflow-hidden rounded-full bg-secondary', gaugeClassName)}>
                <span
                    className={cn('h-full', overdue ? 'bg-destructive' : 'bg-success', cancelled === 0 && 'rounded-full')}
                    style={{ width: `${donePercent}%` }}
                />
                {cancelled > 0 ? (
                    <span className="h-full bg-warning" style={{ width: `${cancelledPercent}%` }} />
                ) : null}
            </span>
            <span className="font-mono text-xs text-muted-foreground tabular-nums">
                {t('milestones.progress', { done, total })}
                {cancelled > 0
                    ? ` · ${
                          cancelled === 1
                              ? t('milestones.progressCancelled', { count: cancelled })
                              : t('milestones.progressCancelledPlural', { count: cancelled })
                      }`
                    : null}
            </span>
        </span>
    );
}