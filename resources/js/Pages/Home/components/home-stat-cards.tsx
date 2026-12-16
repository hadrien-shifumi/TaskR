import { Card, CardContent, CardDescription } from '@/components/ui/card';
import { type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import type { StatsData } from '../home-types';

type StatCardsProps = {
    stats: StatsData;
};

/** The four headline counters — open issues, overdue, hours logged this
 *  week, active projects — as a responsive card grid. */
export function StatCards({ stats }: StatCardsProps) {
    const { t } = useTranslation();

    const statCards: { label: string; value: ReactNode; hint: string; danger?: boolean }[] = [
        { label: t('home.stats.openIssues'), value: stats.openIssues, hint: t('home.stats.openIssuesHint', { total: stats.totalIssues }) },
        {
            label: t('home.stats.overdue'),
            value: stats.overdueIssues,
            hint: t('home.stats.overdueHint'),
            danger: stats.overdueIssues > 0,
        },
        {
            label: t('home.stats.hoursLogged'),
            value: (
                <>
                    {stats.loggedHoursThisWeek}
                    <span className="text-[15px] text-muted-foreground"> h</span>
                </>
            ),
            hint: t('home.stats.hoursHint'),
        },
        {
            label: t('home.stats.activeProjects'),
            value: stats.activeProjects,
            hint:
                stats.archivedProjects > 0
                    ? t('home.stats.archivedHint', { count: stats.archivedProjects })
                    : t('home.stats.noArchivedHint'),
        },
    ];

    return (
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            {statCards.map((card) => (
                <Card key={card.label} className="gap-2 py-5">
                    <CardDescription className="px-5">{card.label}</CardDescription>
                    <CardContent className="px-5">
                        <p
                            className={`font-mono text-[28px] leading-tight font-semibold tracking-tight tabular-nums ${
                                card.danger ? 'text-destructive' : ''
                            }`}
                        >
                            {card.value}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">{card.hint}</p>
                    </CardContent>
                </Card>
            ))}
        </div>
    );
}
