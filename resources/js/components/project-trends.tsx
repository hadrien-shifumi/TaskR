import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { router } from '@inertiajs/react';
import { cn } from 'cn';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PROJECT_TREND_VIEWS, type ChartView } from './project-trends-views';
import type { Period, ProjectTrendsProps } from './project-trends-types';

export type { IssuesByCategory, Period, TrendPoint, TrendsData } from './project-trends-types';

const PERIODS: Period[] = ['30', '90', 'all'];

const PERIOD_LABELS: Record<Period, string> = {
    '30': 'projectHealth.trendsPeriod30',
    '90': 'projectHealth.trendsPeriod90',
    all: 'projectHealth.trendsPeriodAll',
};

/** The card opens on the first registered view. */
const DEFAULT_VIEW = PROJECT_TREND_VIEWS[0];

/**
 * Charts of a project, one on display at a time — a vertical icon rail on
 * the left picks the view (PROJECT_TREND_VIEWS). The shell owns the card,
 * the rail and the pane header: a time series view gets the period selector
 * there (the period lives in the page URL and reloads the trends prop only
 * — server-computed series, no client fetching), a snapshot a title alone.
 */
export function ProjectTrends(props: ProjectTrendsProps) {
    const { projectId, trends } = props;
    const { t } = useTranslation();
    const [viewKey, setViewKey] = useState<ChartView['key']>(DEFAULT_VIEW.key);

    const view = PROJECT_TREND_VIEWS.find(({ key }) => key === viewKey) ?? DEFAULT_VIEW;
    const { Pane } = view;

    const changePeriod = (period: Period | null) => {
        if (!period) {
            return;
        }

        router.get(route('projects.health', projectId), { period }, {
            preserveState: true,
            preserveScroll: true,
            only: ['trends'],
        });
    };

    return (
        <Card className="py-5" data-test="trends">
            <CardContent className="flex items-start gap-4 px-5">
                {/* Left rail: one icon per view, the pressed one is on display.
                    The rail never grows taller than the chart zone (h-64): an
                    icon that does not fit stacks in a next column instead of
                    overflowing or being clipped. */}
                <div
                    role="group"
                    aria-label={t('projectHealth.trendsViews')}
                    className="flex max-h-64 shrink-0 flex-col flex-wrap content-start gap-1"
                    data-test="trends-views"
                >
                    {PROJECT_TREND_VIEWS.map(({ key, label, icon: Icon }) => {
                        const active = key === view.key;

                        return (
                            <Tooltip key={key}>
                                <TooltipTrigger
                                    render={
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon-sm"
                                            aria-label={t(label)}
                                            aria-pressed={active}
                                            data-test={`trends-view-${key}`}
                                            onClick={() => setViewKey(key)}
                                            className={cn(
                                                'text-muted-foreground',
                                                active && 'bg-secondary text-foreground hover:bg-secondary dark:hover:bg-secondary',
                                            )}
                                        >
                                            <Icon aria-hidden />
                                        </Button>
                                    }
                                />
                                <TooltipContent side="right">{t(label)}</TooltipContent>
                            </Tooltip>
                        );
                    })}
                </div>

                <div className="grid min-w-0 flex-1 content-start gap-3.5" data-test="trends-pane">
                    {/* Pane header: the view title, then the controls of the
                        view — the period selector on time series views. The
                        controls wrap under the title when the pane narrows. */}
                    <div
                        className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2"
                        data-test="trends-pane-header"
                    >
                        <h2 className="text-base font-semibold">{t(view.label)}</h2>

                        {view.timeSeries ? (
                            <Select value={trends.period} onValueChange={changePeriod}>
                                <SelectTrigger
                                    size="sm"
                                    className="ml-auto w-44"
                                    data-test="trends-period"
                                    aria-label={t('projectHealth.trendsPeriod')}
                                >
                                    <SelectValue>
                                        {t(PERIOD_LABELS[trends.period])}
                                    </SelectValue>
                                </SelectTrigger>
                                <SelectContent>
                                    {PERIODS.map((period) => (
                                        <SelectItem key={period} value={period}>
                                            {t(PERIOD_LABELS[period])}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        ) : null}
                    </div>

                    <Pane {...props} />
                </div>
            </CardContent>
        </Card>
    );
}
