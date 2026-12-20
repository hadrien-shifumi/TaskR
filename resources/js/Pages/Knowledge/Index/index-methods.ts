import i18n from '@/i18n';
import type { ProjectOption } from '@/components/knowledge-sidebar';
import type { KnowledgeExportRow } from './index-types';

/** Sentinel value of the project select for the transverse scope. */
export const NO_PROJECT = '__none__';

/** Empty state of the edit form (snake_case keys, backend validation). */
export const emptyForm = { title: '', body: '', project_id: '', parent_id: '' };

/** Local draft of an in-progress edit — survives an accidental close. */
export type KnowledgeDraft = { title: string; body: string; savedAt: string };

const draftKey = (pageId: string): string => `knowledge-draft:${pageId}`;

export function readDraft(pageId: string): KnowledgeDraft | null {
    try {
        const raw = localStorage.getItem(draftKey(pageId));
        if (raw === null) {
            return null;
        }
        const parsed = JSON.parse(raw) as Partial<KnowledgeDraft>;
        if (
            typeof parsed.title !== 'string' ||
            typeof parsed.body !== 'string' ||
            typeof parsed.savedAt !== 'string'
        ) {
            return null;
        }
        return { title: parsed.title, body: parsed.body, savedAt: parsed.savedAt };
    } catch {
        return null;
    }
}

export function writeDraft(pageId: string, title: string, body: string): void {
    try {
        localStorage.setItem(
            draftKey(pageId),
            JSON.stringify({ title, body, savedAt: new Date().toISOString() }),
        );
    } catch {
        // Storage unavailable or full: the draft is best-effort.
    }
}

export function discardDraft(pageId: string): void {
    try {
        localStorage.removeItem(draftKey(pageId));
    } catch {
        // Ignore.
    }
}

/** Name of a project option — null without an id (the transverse scope). */
export function projectName(projects: ProjectOption[], projectId: string | null): string | null {
    return projectId ? (projects.find((project) => project.id === projectId)?.name ?? null) : null;
}

/** True while the export still moves — request recorded or rendering. */
export function isExportActive(row: KnowledgeExportRow): boolean {
    return row.status === 'pending' || row.status === 'rendering';
}

/**
 * Compact human file size in the active UI language
 * ("1,4 Mo" / "1.4 MB", "512 o" / "512 B").
 */
export function formatBytes(bytes: number): string {
    const format = new Intl.NumberFormat(i18n.language, { maximumFractionDigits: 1 });

    if (bytes < 1024) {
        return i18n.language === 'fr' ? `${format.format(bytes)} o` : `${format.format(bytes)} B`;
    }

    const units = i18n.language === 'fr' ? ['Ko', 'Mo', 'Go'] : ['KB', 'MB', 'GB'];

    let value = bytes;
    let unit = -1;

    do {
        value /= 1024;
        unit += 1;
    } while (value >= 1024 && unit < units.length - 1);

    return `${format.format(value)} ${units[unit]}`;
}
