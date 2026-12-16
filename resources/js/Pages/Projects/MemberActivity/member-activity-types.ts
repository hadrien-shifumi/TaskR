import type { ActivityEvent } from '@/Pages/Issues/Show/show-types';

/** An open issue assigned to the member on the project. */
export interface AssignedIssue {
    id: string;
    title: string;
    statusId: string;
    statusName: string;
    statusCategory: string;
    priority: string;
    dueDate: string | null;
    overdue: boolean;
}

/** Server-side pagination meta of the member journal. */
export interface Pagination {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
    from: number | null;
    to: number | null;
}

/** Inertia props of the project member activity page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    member: { id: number; name: string };
    assignedIssues: AssignedIssue[];
    issuesCount: number;
    events: ActivityEvent[];
    pagination: Pagination;
};
