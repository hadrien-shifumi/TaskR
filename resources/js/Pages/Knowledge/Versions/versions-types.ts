import type { PageRef, ProjectOption } from '@/components/knowledge-sidebar';

/** The knowledge page whose history is listed — the responder's payload. */
export interface PageDetail {
    id: string;
    title: string;
    body: string;
    parentId: string | null;
    projectId: string | null;
    lastEditor: string | null;
    updatedAt: string | null;
}

/** One version row of the history list. */
export interface VersionItem {
    id: string;
    title: string;
    editor: string | null;
    createdAt: string | null;
}

/** Full body payload of a single version, fetched for the preview dialog. */
export interface VersionDetail {
    id: string;
    title: string;
    body: string;
    editor: string | null;
    createdAt: string | null;
}

/** Inertia props of the knowledge versions page. */
export type PageProps = {
    page: PageDetail;
    versions: VersionItem[];
    pages: PageRef[];
    projects: ProjectOption[];
};
