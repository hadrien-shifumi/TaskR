import type { ArchivedFilters } from './archives-types';

/** Priorities offered by the filter select, in display order. */
export const PRIORITY_OPTIONS = ['none', 'low', 'high', 'urgent'] as const;

/** The five filter fields as a query object; empty values drop their param
 *  so filtered URLs stay clean and shareable. */
export function filterParams(filters: ArchivedFilters): Record<string, string> {
    const params: Record<string, string> = {};
    if (filters.status !== '') {
        params.status = filters.status;
    }
    if (filters.priority !== '') {
        params.priority = filters.priority;
    }
    if (filters.assignee !== '') {
        params.assignee = filters.assignee;
    }
    if (filters.archivedFrom !== '') {
        params.archived_from = filters.archivedFrom;
    }
    if (filters.archivedTo !== '') {
        params.archived_to = filters.archivedTo;
    }

    return params;
}

/** True once at least one filter is set — the empty state then speaks of
 *  the filters instead of of an empty archive. */
export function hasActiveFilters(filters: ArchivedFilters): boolean {
    return (
        filters.status !== '' ||
        filters.priority !== '' ||
        filters.assignee !== '' ||
        filters.archivedFrom !== '' ||
        filters.archivedTo !== ''
    );
}