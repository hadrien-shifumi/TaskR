import { CHART_TOOLTIP_STYLE } from '@/components/chart-tooltip-style';
import { formatDate, formatShortDate } from '@/lib/format-date';
import { useTranslation } from 'react-i18next';
import { CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip as ChartTooltip, XAxis, YAxis } from 'recharts';
import type { TrendsData } from './project-trends-types';

/** Series colors come from the design tokens (light and dark aware). */
const SERIES = [
    { key: 'opened', label: 'projectHealth.trendsOpened', color: 'var(--info)' },
    { key: 'closed', label: 'projectHealth.trendsClosed', color: 'var(--success)' },
    { key: 'moved', label: 'projectHealth.trendsMoved', color: 'var(--chart-3)' },
] as const;

/**
 * Daily opened / closed / moved series over the selected period. The pane
 * plots the server-computed `trends` prop only — the period selector lives
 * in the card header and reloads that prop.
 */
export function TrendChartPane({ trends }: { trends: TrendsData }) {
    const { t } = useTranslation();

    // The journal only dates back to its introduction: when the selected
    // window starts before it, closures and moves read as zero until then.
    const windowStart = trends.points[0] ? new Date(trends.points[0].date) : null;
    const journalFrom = trends.journalSince !== null ? new Date(trends.journalSince) : null;
    const journalCutsTheWindow =
        windowStart !== null && journalFrom !== null && windowStart.getTime() < journalFrom.getTime();

    return (
        <div className="grid content-start gap-3.5">
            <div className="h-64" data-test="trends-chart">
                {/* recharts 3 measures the chart inside a ResponsiveContainer: without
                    one the wrapper never reports a size and renders no SVG at all. */}
                <ResponsiveContainer width="100%" height="100%">
                    <LineChart
                        data={trends.points}
                        margin={{ top: 4, right: 8, bottom: 0, left: -16 }}
                    >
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
