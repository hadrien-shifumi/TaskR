import type { PageRef, ProjectOption } from '@/components/knowledge-sidebar';

/** Page open in the reader: the full show payload of a knowledge page. */
export interface SelectedPage {
    id: string;
    title: string;
    body: string;
    parentId: string | null;
    projectId: string | null;
    parentChain: { id: string; title: string }[];
    children: PageRef[];
    lastEditor: string | null;
    updatedAt: string | null;
}

/** Semantic or lexical search hit, with its relevance score. */
export interface SearchResult {
    id: string;
    title: string;
    excerpt: string;
    score: number;
    projectId: string | null;
    parentChain: { id: string; title: string }[];
}

/** One row of the exports panel, as the backend presenter shapes it. */
export interface KnowledgeExportRow {
    id: string;
    status: 'pending' | 'rendering' | 'ready' | 'failed';
    sectionsDone: number;
    sectionsTotal: number;
    pageCount: number | null;
    fileSize: number | null;
    requestedAt: string | null;
    downloadUrl: string | null;
    error: string | null;
}

/** 409 edit-conflict payload returned by the update endpoint. */
export interface ConflictInfo {
    lastEditor: string | null;
    lastEditorId: number;
    updatedAt: string;
}

/** Inertia props of the knowledge index page, as the responder renders them. */
export type PageProps = {
    pages: PageRef[];
    projects: ProjectOption[];
    selected: SelectedPage | null;
    projectFilter?: string | null;
    query?: string;
    results?: SearchResult[];
    searchUnavailable?: boolean;
    searchMode?: 'semantic' | 'lexical';
    /** Present only while the sidebar filter is a real project scope. */
    exports?: KnowledgeExportRow[];
};
