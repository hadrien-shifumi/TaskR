import { ChartEmptyState } from '@/components/chart-empty-state';
import { ChartLegend } from '@/components/chart-legend';
import { CHART_TOOLTIP_STYLE } from '@/components/chart-tooltip-style';
import { useTranslation } from 'react-i18next';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip as ChartTooltip } from 'recharts';
import type { IssuesByCategory } from './project-trends-types';

/**
 * Pie slices follow the distribution bars' semantic colors: backlog muted,
 * in progress info, done success. Cancelled tickets never appear — the pie
 * is a snapshot of the active load only (archived ones are already absent
 * from the payload).
 */
export const PIE_SERIES = [
    { key: 'backlog', label: 'statusCategory.backlog', color: 'var(--muted-foreground)' },
    { key: 'in_progress', label: 'statusCategory.in_progress', color: 'var(--info)' },
    { key: 'done', label: 'statusCategory.done', color: 'var(--success)' },
] as const;

/** Current tickets by status category, pie chart — a snapshot of the health payload. */
export function TicketsByTypePane({ categories }: { categories: IssuesByCategory }) {
    const { t } = useTranslation();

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
        <div className="grid content-start gap-3.5" data-test="trends-type">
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
                            <ChartTooltip contentStyle={CHART_TOOLTIP_STYLE} />
                        </PieChart>
                    </ResponsiveContainer>
                ) : (
                    <ChartEmptyState message={t('projectHealth.issuesByTypeEmpty')} />
                )}
            </div>

            <ChartLegend
                testId="trends-type-legend"
                itemTestId={(key) => `pie-legend-${key}`}
                items={PIE_SERIES.map((series) => ({
                    key: series.key,
                    label: t(series.label),
                    value: categories[series.key],
                    color: series.color,
                }))}
            />
        </div>
    );
}
