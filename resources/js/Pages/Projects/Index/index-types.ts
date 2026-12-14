import type { ProjectRow } from '@/types';

/** One row of the projects table — shared shape, declared in `@/types` because
 *  the archived dialog and the project row are reused across pages. */
export type { ProjectRow };

/** Inertia props of the projects index page. */
export type PageProps = {
    projects: {
        active: ProjectRow[];
        archived: ProjectRow[];
    };
};
