import type { IssueRow } from '@/types';
import type { ProjectBoard } from './index-types';
import type { SortKey } from './components/sortable-head';

/** All status categories offered by the category filter select. */
export const CATEGORY_OPTIONS = ['backlog', 'in_progress', 'done', 'cancelled'] as const;

/** All priorities offered by the priority filter select. */
export const PRIORITY_OPTIONS = ['none', 'low', 'high', 'urgent'] as const;

/** Sort keys accepted by the list (mirrors ListIssues::SORT_KEYS). */
export const SORT_KEYS: SortKey[] = ['created', 'priority', 'due_date', 'status', 'project'];

/** Props that change when the list refetches: the partial reload
 *  keeps every other prop (labels, members, templates, saved views…)
 *  untouched, so a filter change only pays for the list itself. */
export const LIST_ONLY_PROPS = ['issues', 'total', 'totalUnfiltered', 'page', 'perPage', 'filters'];

/** Props that change when the kanban refetches: the boards are a
 *  deferred prop, everything else stays behind. */
export const KANBAN_ONLY_PROPS = ['projectBoards', 'filters'];

/** Reads a scalar URL filter; array filters (label) read as '' here. */
export function readFilter(filters: Record<string, string | string[]>, key: string): string {
    const value = filters[key];
    return typeof value === 'string' ? value : '';
}

/** Reads a multi-valued URL filter (label); a scalar param reads as one value. */
export function readMultiFilter(filters: Record<string, string | string[]>, key: string): string[] {
    const value = filters[key];
    if (Array.isArray(value)) {
        return value;
    }
    return typeof value === 'string' && value !== '' ? [value] : [];
}

/** Current sort — `created` (newest first) is the default order; the
 *  direction is desc for that default, asc for every other key. */
export function resolveSort(filters: Record<string, string | string[]>): { sort: SortKey; dir: 'asc' | 'desc' } {
    const sort = SORT_KEYS.find((key) => key === readFilter(filters, 'sort')) ?? 'created';
    const requestedDir = readFilter(filters, 'dir');
    const dir: 'asc' | 'desc' =
        requestedDir === 'asc' || requestedDir === 'desc'
            ? requestedDir
            : sort === 'created'
              ? 'desc'
              : 'asc';

    return { sort, dir };
}

/** Number of issues currently visible — read from the list, or summed
 *  from the boards' columns in kanban view. */
export function visibleIssuesCount(
    view: 'list' | 'kanban',
    projectBoards: ProjectBoard[] | undefined,
    issues: IssueRow[] | undefined,
): number {
    if (view === 'kanban') {
        return (projectBoards ?? []).reduce(
            (sum, board) =>
                sum + board.columns.reduce((colSum, col) => colSum + col.issuesCount, 0),
            0,
        );
    }

    return issues?.length ?? 0;
}

/** Pagination state of the list: current page, page size and the page
 *  count derived from the filtered total. */
export function resolvePagination(
    page: number | undefined,
    perPage: number | undefined,
    total: number | undefined,
    visibleCount: number,
): { currentPage: number; pageSize: number; filteredTotal: number; lastPage: number } {
    const currentPage = page ?? 1;
    const pageSize = perPage ?? 50;
    const filteredTotal = total ?? visibleCount;
    const lastPage = Math.max(1, Math.ceil(filteredTotal / pageSize));

    return { currentPage, pageSize, filteredTotal, lastPage };
}
