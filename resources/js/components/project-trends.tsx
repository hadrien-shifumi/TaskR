import { Card, CardContent } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatDate, formatShortDate } from '@/lib/format-date';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { CartesianGrid, Cell, Legend, Line, LineChart, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

/** One day of the trend series, zero-filled by the backend. */
export interface TrendPoint {
    date: string;
    opened: number;
    closed: number;
    moved: number;
}

/** Backend payload of the trend charts (Projects/Health). */
export interface TrendsData {
    period: '30' | '90' | 'all';
    points: TrendPoint[];
    /** Day of the first journalled status change; closures and moves only exist from then on. */
    journalSince: string | null;
}

/** Current ticket counts per status category (the Health payload). */
export interface IssuesByCategory {
    backlog: number;
    in_progress: number;
    done: number;
    cancelled: number;
}

type Period = TrendsData['period'];

const PERIODS: Period[] = ['30', '90', 'all'];

const PERIOD_LABELS: Record<Period, string> = {
    '30': 'projectHealth.trendsPeriod30',
    '90': 'projectHealth.trendsPeriod90',
    all: 'projectHealth.trendsPeriodAll',
};

/** Series colors come from the design tokens (light and dark aware). */
const SERIES = [
    { key: 'opened', label: 'projectHealth.trendsOpened', color: 'var(--info)' },
    { key: 'closed', label: 'projectHealth.trendsClosed', color: 'var(--success)' },
    { key: 'moved', label: 'projectHealth.trendsMoved', color: 'var(--chart-3)' },
] as const;

/**
 * Pie slices follow the distribution bars' semantic colors: backlog muted,
 * in progress info, done success. Cancelled tickets never appear — the pie
 * is a snapshot of the active load only (archived ones are already absent
 * from the payload).
 */
const PIE_SERIES = [
    { key: 'backlog', label: 'statusCategory.backlog', color: 'var(--muted-foreground)' },
    { key: 'in_progress', label: 'statusCategory.in_progress', color: 'var(--info)' },
    { key: 'done', label: 'statusCategory.done', color: 'var(--success)' },
] as const;

type ProjectTrendsProps = {
    projectId: string;
    trends: TrendsData;
    /** Current per-category counts: feeds the issues-by-type pie. */
    categories: IssuesByCategory;
};

/**
 * Daily trend chart of a project (opened / closed / moved issues) with its
 * period selector, split vertically with an issues-by-type pie chart. The
 * period lives in the page URL: switching reloads the trends prop only
 * (server-computed series, no client fetching); the pie stays a current
 * snapshot of the health payload.
 */
export function ProjectTrends({ projectId, trends, categories }: ProjectTrendsProps) {
    const { t } = useTranslation();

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

    // The journal only dates back to its introduction: when the selected
    // window starts before it, closures and moves read as zero until then.
    const windowStart = trends.points[0] ? new Date(trends.points[0].date) : null;
    const journalFrom = trends.journalSince !== null ? new Date(trends.journalSince) : null;
    const journalCutsTheWindow =
        windowStart !== null && journalFrom !== null && windowStart.getTime() < journalFrom.getTime();

    // Pie data: visible categories only — cancelled tickets stay out of the
    // pie entirely.
    const pieData = PIE_SERIES
        .map((series) => ({
            key: series.key,
            name: t(series.label),
            value: categories[series.key],
            color: series.color,
        }))
        .filter((slice) => slice.value > 0);

    return (
        <Card className="py-5" data-test="trends">
            <CardContent className="grid gap-6 px-5 md:grid-cols-2">
                {/* Left pane: daily trend chart (opened / closed / moved) */}
                <div className="grid content-start gap-3.5">
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="text-base font-semibold">{t('projectHealth.trends')}</h2>
                        <Select value={trends.period} onValueChange={changePeriod}>
                            <SelectTrigger
                                size="sm"
                                className="w-44"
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
                    </div>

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
                                <Tooltip
                                    contentStyle={{
                                        background: 'var(--card)',
                                        border: '1px solid var(--border)',
                                        borderRadius: 8,
                                        fontSize: 12,
                                    }}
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

                {/* Right pane: current tickets by type, pie chart */}
                <div className="grid content-start gap-3.5" data-test="trends-type">
                    <h2 className="text-base font-semibold">{t('projectHealth.issuesByType')}</h2>

                    <div className="h-64" data-test="trends-type-chart">
                        {pieData.length > 0 ? (
                            <ResponsiveContainer width="100%" height="100%">
                                <PieChart>
                                    <Pie
                                        data={pieData}
                                        dataKey="value"
                                        nameKey="name"
                                        outerRadius="80%"
                                        stroke="var(--card)"
                                        strokeWidth={2}
                                    >
                                        {pieData.map((slice) => (
                                            <Cell key={slice.key} fill={slice.color} />
                                        ))}
                                    </Pie>
                                    <Tooltip
                                        contentStyle={{
                                            background: 'var(--card)',
                                            border: '1px solid var(--border)',
                                            borderRadius: 8,
                                            fontSize: 12,
                                        }}
                                    />
                                </PieChart>
                            </ResponsiveContainer>
                        ) : (
                            <p className="grid h-full place-items-center text-xs text-muted-foreground">
                                {t('projectHealth.issuesByTypeEmpty')}
                            </p>
                        )}
                    </div>

                    {/* Horizontal row, mirroring the line chart's legend: items
                        flow inline and wrap on narrow panes. */}
                    <ul
                        className="flex flex-wrap items-center justify-center gap-x-2.5 gap-y-1 text-xs"
                        data-test="trends-type-legend"
                    >
                        {PIE_SERIES.map((series) => (
                            <li
                                key={series.key}
                                data-test={`pie-legend-${series.key}`}
                                className="flex items-center gap-1.5"
                            >
                                <span
                                    className="size-2 shrink-0 rounded-full"
                                    style={{ backgroundColor: series.color }}
                                    aria-hidden
                                />
                                <span>{t(series.label)}</span>
                                <span className="font-mono text-muted-foreground tabular-nums">
                                    {categories[series.key]}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            </CardContent>
        </Card>
    );
}