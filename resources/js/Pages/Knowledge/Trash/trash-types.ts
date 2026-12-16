/** A page sitting in the knowledge trash: one row of the table. */
export interface TrashedPage {
    id: string;
    title: string;
    deletedAt: string | null;
    deletedBy: string | null;
    deletedReason: string | null;
    projectId: string | null;
    projectName: string | null;
}

/** A knowledge page referenced for the restore destination. */
export interface PageRef {
    id: string;
    title: string;
    parentId: string | null;
    projectId: string | null;
    updatedAt: string | null;
}

/** A project selectable as restore destination. */
export interface ProjectOption {
    id: string;
    name: string;
}

/** Inertia props of the knowledge trash page. */
export type PageProps = {
    trashedPages: TrashedPage[];
    pages: PageRef[];
    projects: ProjectOption[];
};
