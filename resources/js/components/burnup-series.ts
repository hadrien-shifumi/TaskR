import type { IssuesByCategory, TrendPoint } from './project-trends-types';

/** One day of the burn-up: the cumulative opened scope and the cumulative
 *  done realised — the gap between the two is the unfinished work. */
export interface BurnupRow {
    date: string;
    opened: number;
    done: number;
}

/** The three summary values of the burn-up view. */
export interface BurnupSummary {
    /** Backlog + in progress, read from the current category counts. */
    remaining: number;
    /** Opened minus closed inside the window. */
    net: number;
    /** Baseline plus the closures journalled inside the window. */
    doneTotal: number;
}

/** Tickets done before the window: the current done count minus the
 *  closures journalled inside the window, floored at zero — reopens and
 *  archives make the subtraction overshoot. */
export function closedBeforeWindow(done: number, closedInWindow: number): number {
    return Math.max(0, done - closedInWindow);
}

/** The burn-up summary of a window: what is still open today, what the
 *  window netted, and how many tickets are done in total. */
export function burnupSummary(points: TrendPoint[], categories: IssuesByCategory): BurnupSummary {
    const opened = points.reduce((sum, point) => sum + point.opened, 0);
    const closed = points.reduce((sum, point) => sum + point.closed, 0);

    return {
        remaining: categories.backlog + categories.in_progress,
        net: opened - closed,
        doneTotal: closedBeforeWindow(categories.done, closed) + closed,
    };
}

/** The cumulative rows the chart plots: opened sums inside the window,
 *  done starts at the baseline and adds the window closures. */
export function burnupRows(points: TrendPoint[], baseline: number): BurnupRow[] {
    let opened = 0;
    let done = baseline;

    return points.map((point) => {
        opened += point.opened;
        done += point.closed;

        return { date: point.date, opened, done };
    });
}