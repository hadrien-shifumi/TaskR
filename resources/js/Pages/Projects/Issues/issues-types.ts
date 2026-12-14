import type { HealthData, IssueRow, ProjectRef } from '@/types';

/** Inertia props of the project issues page. */
export type PageProps = {
    project: ProjectRef;
    health: HealthData;
    issues: IssueRow[];
    /** Tickets matching the filters. */
    total: number;
    /** Project total before any filter — the "visible / total" counter. */
    totalUnfiltered: number;
    /** Current list page (1-based). */
    page: number;
    perPage: number;
    filters: Record<string, string>;
};
