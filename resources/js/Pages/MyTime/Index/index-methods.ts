import type { NewLine } from '@/components/timesheet-grid';
import { addDays, currentMonday } from '@/lib/week-dates';
import type { StorePayload } from './index-types';

/** Whether the displayed week is the current one (never go further). */
export function isCurrentWeek(weekStart: string): boolean {
    return weekStart === currentMonday();
}

/** Whether the displayed week is the 8-weeks-back floor of the window. */
export function isOldestWeek(weekStart: string): boolean {
    return weekStart === addDays(currentMonday(), -56);
}

/**
 * The filled lines of the grid as the store payload expects them: cell
 * values that are not finite numbers, or zero and below, are dropped,
 * and empty notes are normalized to null. Each entry keeps its line
 * index, so validation errors (`lines.N.days.DATE`) map back to the row.
 */
export function filledLines(lines: NewLine[]): { index: number; line: StorePayload['lines'][number] }[] {
    const payload: { index: number; line: StorePayload['lines'][number] }[] = [];
    lines.forEach((line, index) => {
        const days: Record<string, number> = {};
        Object.entries(line.days).forEach(([day, value]) => {
            const hours = parseFloat(value);
            if (Number.isFinite(hours) && hours > 0) {
                days[day] = hours;
            }
        });
        if (Object.keys(days).length > 0) {
            payload.push({
                index,
                line: { issueId: line.issueId, note: line.note.trim() !== '' ? line.note.trim() : null, days },
            });
        }
    });
    return payload;
}
