import type { ActivityEvent } from '@/Pages/Issues/Show/show-types';

/** A workspace member offered in the actor filter. */
export interface Actor {
    id: number;
    name: string;
}

/** Server-side pagination meta of the journal feed. */
export interface Pagination {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
    from: number | null;
    to: number | null;
}

/** One status-transition counter row: how often issues moved from → to. */
export interface TransitionRow {
    from: string;
    to: string;
    count: number;
}

/** Inertia props of the project activity page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    issuesCount: number;
    events: ActivityEvent[];
    pagination: Pagination;
    actors: Actor[];
    types: string[];
    transitions: TransitionRow[];
};