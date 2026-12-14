import { HealthBadge } from '@/components/issue-badges';
import { Progress } from '@/components/progress';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { router, useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import type { HealthData } from '@/types';
import { roundPercent } from '../health-methods';
import type { PageProps } from '../health-types';

type ProjectionCardProps = {
    project: PageProps['project'];
    health: HealthData;
};

/** Owner/Manager sidebar: completion vs. expectation, the projection text
 *  and the target-date form that recalculates it. */
export function ProjectionCard({ project, health }: ProjectionCardProps) {
    const { t } = useTranslation();

    const targetForm = useForm({
        name: project.name,
        description: project.description ?? '',
        target_date: project.targetDate ?? '',
    });

    const saveTargetDate = (event: React.FormEvent) => {
        event.preventDefault();
        targetForm.patch(route('projects.update', project.id), {
            onSuccess: () => router.get(route('projects.health', project.id)),
        });
    };

    const completion = roundPercent(health.completionPercentage);
    const expected = roundPercent(health.expectedPercentage);
    const weighted = roundPercent(health.weightedCompletionPercentage);
    const leaf = roundPercent(health.leafCompletionPercentage);
    const paceGap = completion !== null && expected !== null ? expected - completion : null;

    return (
        <Card className="py-5">
            <CardContent className="grid gap-3.5 px-5">
                <div className="flex items-center justify-between gap-2">
                    <h2 className="text-base font-semibold">{t('projectHealth.projection')}</h2>
                    <span data-test="projection-status">
                        <HealthBadge status={health.status} />
                    </span>
                </div>
                <div data-test="projection-done">
                    <div className="mb-1.5 flex items-center justify-between text-sm">
                        <span className="text-muted-foreground">{t('projectHealth.doneToDate')}</span>
                        <span className="font-mono font-semibold tabular-nums">{completion ?? 0}%</span>
                    </div>
                    <Progress value={completion ?? 0} color="success" />
                    <p className="mt-1.5 flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                        <span data-test="stat-weighted" title={t('projectHealth.statWeightedHint')}>
                            {t('projectHealth.statWeighted')}{' '}
                            <span className="font-mono text-foreground tabular-nums">
                                {weighted !== null ? `${weighted} %` : '—'}
                            </span>
                        </span>
                        <span data-test="stat-leaf" title={t('projectHealth.statLeafHint')}>
                            {t('projectHealth.statLeaf')}{' '}
                            <span className="font-mono text-foreground tabular-nums">
                                {leaf !== null ? `${leaf} %` : '—'}
                            </span>
                        </span>
                    </p>
                </div>
                <div data-test="projection-expected">
                    <div className="mb-1.5 flex items-center justify-between text-sm">
                        <span className="text-muted-foreground">{t('projectHealth.expectedToDate')}</span>
                        <span className="font-mono font-semibold tabular-nums">
                            {expected !== null ? `${expected}%` : '—'}
                        </span>
                    </div>
                    <Progress
                        value={expected ?? 0}
                        color={health.status === 'late' ? 'destructive' : 'muted'}
                    />
                </div>
                <hr className="border-border" />
                <p className="text-[12.5px] text-muted-foreground">
                    {health.targetDate === null ? (
                        t('projectHealth.noTargetProjection')
                    ) : health.status === 'late' && paceGap !== null ? (
                        <>
                            {t('projectHealth.lateProjection', {
                                date: formatDate(health.targetDate),
                                gap: paceGap,
                            })}{' '}
                            <strong className="text-destructive">{t('projectHealth.lateWord')}</strong>
                            {t('projectHealth.projectionSuffix')}
                        </>
                    ) : (
                        <>
                            {t('projectHealth.targetProjection', { date: formatDate(health.targetDate) })}
                        </>
                    )}
                </p>
                <form className="grid gap-2" onSubmit={saveTargetDate}>
                    <label className="grid gap-1.5 text-sm" htmlFor="target-date">
                        <span className="text-muted-foreground">{t('projectForm.targetDate')}</span>
                        <Input
                            id="target-date"
                            data-test="target-date-input"
                            type="date"
                            value={targetForm.data.target_date}
                            onChange={(e) => targetForm.setData('target_date', e.target.value)}
                            aria-invalid={targetForm.errors.target_date ? true : undefined}
                        />
                    </label>
                    {targetForm.errors.target_date ? (
                        <p className="text-sm text-destructive">{targetForm.errors.target_date}</p>
                    ) : null}
                    <Button
                        type="submit"
                        variant="outline"
                        size="sm"
                        data-test="recalculate-projection"
                        disabled={targetForm.processing}
                    >
                        {t('projectHealth.recalculate')}
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}