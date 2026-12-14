/** Props that change when the list refetches: the partial reload keeps the
 *  header props behind. */
export const LIST_ONLY_PROPS = ['issues', 'total', 'totalUnfiltered', 'page', 'perPage', 'filters'];

/** Number of pages of the filtered list, never below 1. */
export function lastPageOf(total: number, perPage: number): number {
    return Math.max(1, Math.ceil(total / perPage));
}

/** True once at least one filter is set — the empty state then speaks of
 *  the filters instead of of an empty project. */
export function hasActiveFilters(filters: Record<string, string>): boolean {
    return Object.keys(filters).length > 0;
}

/** Sets one URL filter; an empty value removes the param so filtered URLs
 *  stay clean and shareable, and the list returns to page 1. */
export function withFilter(
    filters: Record<string, string>,
    key: string,
    value: string,
): Record<string, string> {
    const next: Record<string, string> = { ...filters };
    if (value === '') {
        delete next[key];
    } else {
        next[key] = value;
    }
    delete next.page;
    return next;
}

/** Query params of a list page, keeping every active filter; page 1 has no
 *  `page` param. */
export function pageParams(
    filters: Record<string, string>,
    target: number,
): Record<string, string> {
    const next: Record<string, string> = { ...filters };
    if (target <= 1) {
        delete next.page;
    } else {
        next.page = String(target);
    }
    return next;
}
