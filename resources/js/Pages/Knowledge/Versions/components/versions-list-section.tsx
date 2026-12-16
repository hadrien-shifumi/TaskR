import type { ProjectOption } from '@/components/knowledge-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/lib/format-date';
import { Eye, GitCompareArrows, History, RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { projectName } from '../versions-methods';
import type { PageDetail, VersionItem } from '../versions-types';

type VersionsListSectionProps = {
    page: PageDetail;
    versions: VersionItem[];
    projects: ProjectOption[];
    onCompare: (version: VersionItem) => void;
    onPreview: (version: VersionItem) => void;
    onRestore: (version: VersionItem) => void;
};

/** History card for the page: header with project badge and version count,
 *  then one row per version with its compare / preview / restore actions. */
export function VersionsListSection({
    page,
    versions,
    projects,
    onCompare,
    onPreview,
    onRestore,
}: VersionsListSectionProps) {
    const { t } = useTranslation();

    return (
        <article className="overflow-hidden rounded-xl border bg-card">
            <header className="flex flex-wrap items-center gap-x-2.5 gap-y-2 border-b px-5 py-3.5">
                <History className="size-4.5 text-muted-foreground" aria-hidden />
                <h2 className="text-base font-semibold tracking-tight">{page.title}</h2>
                {page.projectId ? (
                    <Badge variant="secondary">{projectName(projects, page.projectId)}</Badge>
                ) : (
                    <Badge variant="outline">{t('knowledge.crossWorkspace')}</Badge>
                )}
                <span className="ml-auto rounded-full bg-secondary px-2 py-0.5 font-mono text-[11px] text-muted-foreground tabular-nums">
                    {versions.length}
                </span>
            </header>
            <div className="px-5 py-5">
                <p className="mb-4 text-sm text-muted-foreground">
                    {t('knowledge.versions.description', { title: page.title })}
                </p>

                {versions.length === 0 ? (
                    <div className="rounded-xl border border-dashed px-4 py-8 text-center">
                        <History className="mx-auto size-5 text-muted-foreground" aria-hidden />
                        <p className="mt-2 font-medium">{t('knowledge.versions.noVersions')}</p>
                    </div>
                ) : (
                    <div className="space-y-2">
                        {versions.map((version) => (
                            <div
                                key={version.id}
                                className="flex items-center justify-between gap-4 rounded-lg border px-4 py-3"
                            >
                                <div className="min-w-0">
                                    <p className="truncate font-medium">{version.title}</p>
                                    <p className="text-sm text-muted-foreground">
                                        {version.editor
                                            ? t('knowledge.versions.editedBy', { editor: version.editor })
                                            : null}
                                        {version.editor && version.createdAt ? ' · ' : null}
                                        {version.createdAt ? formatDate(version.createdAt) : null}
                                    </p>
                                </div>
                                <div className="flex shrink-0 items-center gap-2">
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        disabled={versions.length < 2}
                                        onClick={() => onCompare(version)}
                                    >
                                        <GitCompareArrows aria-hidden />
                                        {t('knowledge.versions.compare')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => onPreview(version)}
                                    >
                                        <Eye aria-hidden />
                                        {t('knowledge.versions.preview')}
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => onRestore(version)}
                                    >
                                        <RotateCcw aria-hidden />
                                        {t('knowledge.versions.restore')}
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </article>
    );
}
