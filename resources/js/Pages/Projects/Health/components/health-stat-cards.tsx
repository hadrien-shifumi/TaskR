import { Card, CardContent } from '@/components/ui/card';
import { useTranslation } from 'react-i18next';
import type { HealthData } from '@/types';
import { formatHours, roundPercent } from '../health-methods';

type StatCardsProps = {
    health: HealthData;
};

/** Owner/Manager view: the three headline KPI cards. */
export function StatCards({ health }: StatCardsProps) {
    const { t } = useTranslation();
    const completion = roundPercent(health.completionPercentage);

    const statCards = [
        {
            key: 'stat-completed',
            label: t('projectHealth.statCompleted'),
            value: completion !== null ? String(completion) : '—',
            suffix: completion !== null ? ' %' : '',
            hint: t('projectHealth.statCompletedHint', {
                done: health.issuesByCategory.done,
                cancelled: health.issuesByCategory.cancelled,
                total: health.totalIssues,
            }),
        },
        {
            key: 'stat-overdue',
            label: t('projectHealth.statOverdue'),
            value: String(health.overdueIssues),
            hint: t('projectHealth.statOverdueHint'),
            danger: health.overdueIssues > 0,
        },
        {
            key: 'stat-hours',
            label: t('projectHealth.statHours'),
            value: formatHours(health.loggedHours),
            suffix: ` / ${formatHours(health.estimatedHours)} h`,
            hint:
                health.consumptionRatio !== null
                    ? t('projectHealth.consumption', { percent: Math.round(health.consumptionRatio) })
                    : t('projectHealth.noEstimates'),
        },
    ];

    return (
        <div className="mb-6 grid gap-4 sm:grid-cols-3">
            {statCards.map((card) => (
                <Card key={card.key} data-test={card.key} className="gap-2 py-5">
                    <CardContent className="grid gap-1.5 px-5">
                        <p className="text-xs text-muted-foreground">{card.label}</p>
                        <p
                            className={`font-mono text-[28px] leading-none font-semibold tracking-tight tabular-nums ${
                                card.danger ? 'text-destructive' : ''
                            }`}
                        >
                            {card.value}
                            {card.suffix ? (
                                <span className="text-[15px] text-muted-foreground">{card.suffix}</span>
                            ) : null}
                        </p>
                        <p className="text-xs text-muted-foreground">{card.hint}</p>
                    </CardContent>
                </Card>
            ))}
        </div>
    );
}