import { ChartEmptyState } from '@/components/chart-empty-state';
import { CHART_TOOLTIP_STYLE } from '@/components/chart-tooltip-style';
import { useTranslation } from 'react-i18next';
import { Bar, BarChart, CartesianGrid, LabelList, Legend, ResponsiveContainer, Tooltip as ChartTooltip, XAxis, YAxis } from 'recharts';
import { formatHours, roundPercent, workloadChartRows } from '../health-methods';
import type { PersonWorkload } from '../health-types';

type TeamWorkloadChartProps = {
    teamWorkload: PersonWorkload[];
};

/** The two bars of a member row: estimated load (info) and logged time
 *  (success), both from the design tokens. */
const SERIES = [
    { key: 'estimatedHours', label: 'projectHealth.charts.workloadEstimated', color: 'var(--info)' },
    { key: 'loggedHours', label: 'projectHealth.charts.workloadLogged', color: 'var(--success)' },
] as const;

/** One label/value line of the member tooltip. */
function TooltipRow({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex items-baseline justify-between gap-4">
            <span>{label}</span>
            <span className="font-mono font-semibold tabular-nums">{value}</span>
        </div>
    );
}

/** Member tooltip: estimate, logged hours and the consumption they make —
 *  the three numbers a manager compares when a row looks overloaded. */
function WorkloadTooltip({ active, payload }: { active?: boolean; payload?: Array<{ payload: PersonWorkload }> }) {
    const { t } = useTranslation();

    if (!active || payload === undefined || payload.length === 0) {
        return null;
    }

    const person = payload[0].payload;
    const consumption = person.estimatedHours > 0 ? roundPercent((person.loggedHours / person.estimatedHours) * 100) : null;

    return (
        <div className="grid gap-1 text-xs">
            <p className="font-semibold">{person.userName}</p>
            <TooltipRow label={t('projectHealth.charts.workloadEstimated')} value={`${formatHours(person.estimatedHours)} h`} />
            <TooltipRow label={t('projectHealth.charts.workloadLogged')} value={`${formatHours(person.loggedHours)} h`} />
            <TooltipRow label={t('projectHealth.charts.workloadConsumption')} value={consumption !== null ? `${consumption}%` : '—'} />
        </div>
    );
}

/** The value at the end of a bar; a member without hours carries no bar,
 *  no label — a zero label would read as a measurement. */
function BarValueLabel(props: { x?: number; y?: number; width?: number; height?: number; value?: number | string }) {
    const value = typeof props.value === 'number' ? props.value : 0;

    if (value <= 0) {
        return null;
    }

    return (
        <text
            x={(props.x ?? 0) + (props.width ?? 0) + 4}
            y={(props.y ?? 0) + (props.height ?? 0) / 2}
            fill="var(--muted-foreground)"
            fontSize={11}
            dominantBaseline="central"
        >
            {`${formatHours(value)} h`}
        </text>
    );
}

/**
 * Owner/Manager view: the per-member load as horizontal bars — estimated
 * hours (info) against logged hours (success), sorted by estimate so the
 * heaviest rows lead and the hour-less members group at the bottom without
 * bars. Reads the existing teamWorkload payload: no extra query.
 */
export function TeamWorkloadChart({ teamWorkload }: TeamWorkloadChartProps) {
    const { t } = useTranslation();

    const rows = workloadChartRows(teamWorkload);
    const anyHours = rows.some((person) => person.estimatedHours > 0 || person.loggedHours > 0);

    if (!anyHours) {
        return (
            <div data-test="workload-chart">
                <ChartEmptyState message={t('projectHealth.charts.workloadEmpty')} />
            </div>
        );
    }

    return (
        <div data-test="workload-chart" style={{ height: Math.max(160, rows.length * 48) }}>
            <ResponsiveContainer width="100%" height="100%">
                <BarChart data={rows} layout="vertical" margin={{ top: 4, right: 40, bottom: 0, left: 8 }} barCategoryGap="24%">
                    <CartesianGrid strokeDasharray="3 3" stroke="var(--border)" horizontal={false} />
                    <XAxis
                        type="number"
                        tickLine={false}
                        axisLine={false}
                        tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                    />
                    <YAxis
                        type="category"
                        dataKey="userName"
                        width={110}
                        tickLine={false}
                        axisLine={false}
                        tick={{ fill: 'var(--muted-foreground)', fontSize: 11 }}
                    />
                    <ChartTooltip contentStyle={CHART_TOOLTIP_STYLE} content={<WorkloadTooltip />} />
                    <Legend wrapperStyle={{ fontSize: 12 }} />
                    {SERIES.map((series) => (
                        <Bar
                            key={series.key}
                            dataKey={series.key}
                            name={t(series.label)}
                            fill={series.color}
                            maxBarSize={14}
                        >
                            <LabelList dataKey={series.key} position="right" content={<BarValueLabel />} />
                        </Bar>
                    ))}
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}