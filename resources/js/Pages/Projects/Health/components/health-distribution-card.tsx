import { StatusBadge } from '@/components/issue-badges';
import { Progress, type ProgressColor } from '@/components/progress';
import { Card, CardContent } from '@/components/ui/card';
import { useTranslation } from 'react-i18next';
import type { HealthData } from '@/types';

type DistributionCardProps = {
    health: HealthData;
};

/** Issue distribution by status category, as proportion bars. */
export function DistributionCard({ health }: DistributionCardProps) {
    const { t } = useTranslation();

    const meters: { key: string; label: string; value: number; color: ProgressColor }[] = [
        { key: 'done', label: t('statusCategory.done'), value: health.issuesByCategory.done, color: 'success' },
        { key: 'in_progress', label: t('statusCategory.in_progress'), value: health.issuesByCategory.in_progress, color: 'info' },
        { key: 'backlog', label: t('statusCategory.backlog'), value: health.issuesByCategory.backlog, color: 'muted' },
        {
            key: 'cancelled',
            label: t('statusCategory.cancelled'),
            value: health.issuesByCategory.cancelled,
            color: 'muted-soft',
        },
    ];

    return (
        <Card className="py-5">
            <CardContent className="grid gap-3.5 px-5">
                <div className="flex items-center justify-between">
                    <h2 className="text-base font-semibold">{t('projectHealth.distribution')}</h2>
                    <span className="font-mono text-xs text-muted-foreground tabular-nums">
                        {t('projectHealth.issuesCount', { count: health.totalIssues })}
                    </span>
                </div>
                {meters.map((meter) => (
                    <div key={meter.key} data-test={`dist-${meter.key}`} className="flex items-center gap-2.5">
                        <span className="w-23 flex-none">
                            <StatusBadge name={meter.label} category={meter.key} />
                        </span>
                        <Progress
                            value={
                                health.totalIssues > 0
                                    ? Math.round((meter.value / health.totalIssues) * 100)
                                    : 0
                            }
                            color={meter.color}
                            className="flex-1"
                        />
                        <span className="w-9 text-right font-mono text-xs tabular-nums">
                            {meter.value}
                        </span>
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}