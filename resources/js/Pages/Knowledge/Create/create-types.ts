/** A workspace project offered in the scope select. */
export interface ProjectOption {
    id: string;
    name: string;
}

/** Inertia props of the knowledge creation page. */
export type PageProps = {
    projects: ProjectOption[];
    /** Prefill hints riding the query string (project scope, parent, title). */
    prefillProject?: string | null;
    prefillParent?: string | null;
    prefillParentTitle?: string | null;
    prefillTitle?: string | null;
};
