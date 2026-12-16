import type { ProjectOption } from '@/components/knowledge-sidebar';
import { formatDate } from '@/lib/format-date';
import type { VersionItem } from './versions-types';

/** Display name of the project a knowledge page belongs to, null when transverse. */
export function projectName(projects: ProjectOption[], projectId: string | null): string | null {
    return projectId ? (projects.find((project) => project.id === projectId)?.name ?? null) : null;
}

/** "Title · date" label of a version inside the compare selects. */
export function versionOptionLabel(version: VersionItem): string {
    return version.createdAt ? `${version.title} · ${formatDate(version.createdAt)}` : version.title;
}
