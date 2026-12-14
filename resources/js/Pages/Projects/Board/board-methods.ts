import type { CSSProperties } from 'react';
import type { BoardColumn } from './board-types';

/** Lane key of the issues that belong to no hierarchy. */
export const NO_PARENT_LANE = '__none__';

type LaneIssue = {
    id: string;
    title: string;
    root: { id: string; title: string } | null;
    childrenProgress: { done: number; total: number };
};

type LaneColumn<TIssue extends LaneIssue> = { id: string; issues: TIssue[] };

export type Lane<TIssue extends LaneIssue> = {
    /** Root issue id, or NO_PARENT_LANE. */
    id: string;
    /** Root title; null for the "no parent" lane. */
    title: string | null;
    /** Issues of the lane, per column id. */
    issuesByColumn: Record<string, TIssue[]>;
    count: number;
};

/**
 * Swimlanes "by parent": every issue joins the lane of its top-level
 * ancestor; a top-level issue with children opens its own lane; the rest
 * gathers in a trailing "no parent" lane. Lanes keep the board order.
 */
export function groupIntoLanes<TIssue extends LaneIssue>(columns: LaneColumn<TIssue>[]): Lane<TIssue>[] {
    const lanes = new Map<string, Lane<TIssue>>();
    const laneOf = (id: string, title: string | null) => {
        let lane = lanes.get(id);
        if (!lane) {
            lane = { id, title, issuesByColumn: {}, count: 0 };
            lanes.set(id, lane);
        }

        return lane;
    };

    for (const column of columns) {
        for (const issue of column.issues) {
            const lane = issue.root
                ? laneOf(issue.root.id, issue.root.title)
                : issue.childrenProgress.total > 0
                  ? laneOf(issue.id, issue.title)
                  : laneOf(NO_PARENT_LANE, null);
            (lane.issuesByColumn[column.id] ??= []).push(issue);
            lane.count++;
        }
    }

    const ordered = [...lanes.values()].filter((lane) => lane.id !== NO_PARENT_LANE);
    const orphans = lanes.get(NO_PARENT_LANE);

    return orphans ? [...ordered, orphans] : ordered;
}

/** Done and cancelled issue counts of the closed columns — the numbers the
 *  archive-completed confirmation dialog shows. */
export function completedIssueCounts(
    columns: Pick<BoardColumn, 'category' | 'issues'>[],
): { done: number; cancelled: number } {
    return columns.reduce(
        (counts, column) => {
            if (column.category === 'done' || column.category === 'cancelled') {
                counts[column.category] += column.issues.length;
            }

            return counts;
        },
        { done: 0, cancelled: 0 },
    );
}

/** Issues currently visible — the columns carry the filtered cards. */
export function visibleIssuesCount(columns: Pick<BoardColumn, 'issuesCount'>[]): number {
    return columns.reduce((sum, column) => sum + column.issuesCount, 0);
}

/** Columns share the board width, between 232px and 320px each; the
 *  explicit min-width keeps long titles from stretching a column. */
export function boardGridStyle(columnCount: number): CSSProperties {
    return {
        gridTemplateColumns: `repeat(${columnCount}, minmax(232px, 320px))`,
        minWidth: `calc(${columnCount} * 232px + ${Math.max(columnCount - 1, 0)} * 0.875rem)`,
    };
}

/** URL filter params once one key is set: an empty or sentinel value
 *  removes the param so filtered URLs stay clean and shareable. */
export function filterParamsWith(
    filters: Record<string, string>,
    key: string,
    value: string,
): Record<string, string> {
    const params: Record<string, string> = { ...filters };

    if (value === '' || value === 'all' || value === 'none') {
        delete params[key];
    } else {
        params[key] = value;
    }

    return params;
}