/** An archived issue row of the project archive table. */
export interface ArchivedIssue {
    id: string;
    title: string;
    project: { id: string; name: string };
    status: { id: string; name: string; category: string };
    priority: string;
    dueDate: string | null;
    overdue: boolean;
    assignees: { id: number; name: string }[];
    labels: { id: string; name: string; color: string }[];
    archivedAt: string;
}

/** Server-side pagination meta of the archive table. */
export interface Pagination {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
    from: number | null;
    to: number | null;
}

/** The archive URL filters as the server normalizes them: an unknown or
 *  malformed value arrives as ''. */
export interface ArchivedFilters {
    status: string;
    priority: string;
    assignee: string;
    archivedFrom: string;
    archivedTo: string;
}

/** Inertia props of the project archives page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    issues: ArchivedIssue[];
    pagination: Pagination;
    filters: ArchivedFilters;
    statuses: { id: string; name: string; category: string }[];
    members: { id: number; name: string }[];
    canUnarchive: boolean;
};