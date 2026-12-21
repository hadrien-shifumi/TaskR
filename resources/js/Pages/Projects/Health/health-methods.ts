import type { PersonWorkload } from './health-types';

/** Hours render with at most one decimal: 8 → "8", 142.5 → "142.5". */
export function formatHours(hours: number): string {
    return hours.toFixed(1).replace(/\.0$/, '');
}

/** Team workload rows for the chart: estimated hours descending — the
 *  heaviest rows lead, members without any hour group at the bottom
 *  (stable sort: they keep their roster order). */
export function workloadChartRows(teamWorkload: PersonWorkload[]): PersonWorkload[] {
    return [...teamWorkload].sort((a, b) => b.estimatedHours - a.estimatedHours);
}

/** First and last day of the current month, `Y-m-d` — the export window
 *  default, mirroring the server's own fallback: the export is always
 *  bounded, and a cleared bound falls back to the matching month edge. */
export function currentMonthBounds(): { after: string; before: string } {
    const now = new Date();
    const after = new Date(now.getFullYear(), now.getMonth(), 1);
    const before = new Date(now.getFullYear(), now.getMonth() + 1, 0);
    const format = (date: Date) =>
        `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

    return { after: format(after), before: format(before) };
}

/** The maquette shows whole percentages (71 %, 94 %): round at display
 *  time. A missing indicator stays `null` so the UI renders an em dash. */
export function roundPercent(value: number | null | undefined): number | null {
    return value !== null && value !== undefined ? Math.round(value) : null;
}

/** True once the project target date lies in the past — the pagebar meta
 *  text then carries the overdue suffix. */
export function isTargetPassed(targetDate: string | null): boolean {
    return targetDate !== null && targetDate < new Date().toISOString().slice(0, 10);
}