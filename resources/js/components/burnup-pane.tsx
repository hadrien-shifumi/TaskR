import { ChartEmptyState } from '@/components/chart-empty-state';
import { CHART_TOOLTIP_STYLE } from '@/components/chart-tooltip-style';
import { formatDate, formatShortDate } from '@/lib/format-date';
import { useTranslation } from 'react-i18next';
import { CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip as ChartTooltip, XAxis, YAxis } from 'recharts';
import { burnupRows, burnupSummary, closedBeforeWindow } from './burnup-series';
import type { ProjectTrendsProps } from './project-trends-types';

/** Curve colors come from the design tokens, like the trend chart's. */
const SERIES = [
    { key: 'opened', label: 'projectHealth.charts.burnupOpened', color: 'var(--info)' },
    { key: 'done', label: 'projectHealth.charts.burnupDone', color: 'var(--success)' },
] as const;

const SUMMARY = [
    { key: 'remaining', label: 'projectHealth.charts.burnupRemaining', testId: 'burnup-remaining' },
    { key: 'net', label: 'projectHealth.charts.burnupNet', testId: 'burnup-net' },
    { key: 'doneTotal', label: 'projectHealth.charts.burnupDoneTotal', testId: 'burnup-done-total' },
] as const;

/**
 * Burn-up of the selected period: cumulative opened tickets (the scope)
 * against cumulative done tickets (the realised), the gap between the two
 * curves being the unfinished work. Closures only exist from the journal
 * on — the done curve starts at the baseline (the tickets done before the
 * window) and the "tracked since" note applies as it does on the trend
 * chart.
 */
export function BurnupPane({ trends, categories }: ProjectTrendsProps) {
    const { t } = useTranslation();

    if (trends.points.length === 0) {
        return <ChartEmptyState message={t('projectHealth.charts.burnupEmpty')} />;
    }

    const closedInWindow = trends.points.reduce((sum, point) => sum + point.closed, 0);
    const baseline = closedBeforeWindow(categories.done, closedInWindow);
    const rows = burnupRows(trends.points, baseline);
    const summary = burnupSummary(trends.points, categories);

    // Same condition as the trend chart: the journal only dates back to its
    // introduction, so closures read from the baseline until then.
    const windowStart = new Date(rows[0].date);
    const journalFrom = trends.journalSince !== null ? new Date(trends.journalSince) : null;
    const journalCutsTheWindow = journalFrom !== null && windowStart.getTime() < journalFrom.getTime();

    return (
        <div className="grid content-start gap-3.5" data-test="burnup">
            <div className="flex flex-wrap items-center gap-x-6 gap-y-2" data-test="burnup-summary">
                {SUMMARY.map((item) => (
                    <div key={item.key} className="flex items-baseline gap-2" data-test={item.testId}>
                        <span className="text-xs text-muted-foreground">{t(item.label)}</span>
                        <span className="text-sm font-semibold tabular-nums">{summary[item.key]}</span>
                    </div>
                ))}
            </div>

            <div className="h-64" data-test="burnup-chart">
                <ResponsiveContainer width="100%" height="100%">
                    <LineChart data={rows} margin={{ top: 4, right: 8, bottom: 0, left: -16 }}>
                        <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" vertical={false} />
                        <XAxis
                            dataKey="date"
                            tickFormatter={(date: string) => formatShortDate(date)}
                            tickLine={false}
                            axisLine={false}
                            tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                            minTickGap={24}
                        />
                        <YAxis
                            allowDecimals={false}
                            tickLine={false}
                            axisLine={false}
                            width={32}
                            tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                        />
                        <ChartTooltip
                            contentStyle={CHART_TOOLTIP_STYLE}
                            labelFormatter={(label) => formatDate(typeof label === 'string' ? label : null)}
                        />
                        <Legend wrapperStyle={{ fontSize: 12 }} />
                        {SERIES.map((series) => (
                            <Line
                                key={series.key}
                                type="monotone"
                                dataKey={series.key}
                                name={t(series.label)}
                                stroke={series.color}
                                strokeWidth={2}
                                dot={false}
                                activeDot={{ r: 3 }}
                            />
                        ))}
                    </LineChart>
                </ResponsiveContainer>
            </div>

            {journalCutsTheWindow ? (
                <p className="text-xs text-muted-foreground">
                    {t('projectHealth.trendsJournalSince', { date: formatDate(trends.journalSince) })}
                </p>
            ) : null}
        </div>
    );
}