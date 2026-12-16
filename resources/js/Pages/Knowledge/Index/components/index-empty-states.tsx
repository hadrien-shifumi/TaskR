import type { PageRef, ProjectOption } from '@/components/knowledge-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import { BookOpen, Plus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { formatRelativeDate } from '@/lib/format-date';
import { projectName } from '../index-methods';

type IndexEmptyStatesProps = {
    pages: PageRef[];
    projectFilter?: string | null;
    projects: ProjectOption[];
    /** Route to the dedicated full-screen creation page, with optional prefills. */
    openCreating: (init?: { title?: string; projectId?: string; parentId?: string }) => void;
};

/**
 * "Recently updated" — the no-scope landing content: the five pages of
 * the workspace's perimeter touched last, client-side sorted from the
 * `updatedAt` the list payload already carries.
 */
function RecentlyUpdated({
    pages,
    projectName: resolveProjectName,
}: {
    pages: PageRef[];
    projectName: (projectId: string | null) => string | null;
}) {
    const { t } = useTranslation();

    const recent = [...pages]
        .filter((page) => page.updatedAt !== null)
        .sort((a, b) => new Date(b.updatedAt!).getTime() - new Date(a.updatedAt!).getTime())
        .slice(0, 5);

    if (recent.length === 0) {
        return null;
    }

    return (
        <section aria-label={t('knowledge.recentlyUpdated')} data-test="knowledge-recent-pages">
            <div className="mb-3 flex items-center gap-2">
                <h2 className="text-base font-semibold">
                    {t('knowledge.recentlyUpdated')}
                </h2>
                <span className="rounded-full bg-secondary px-2 py-0.5 font-mono text-[11px] text-muted-foreground tabular-nums">
                    {recent.length}
                </span>
            </div>
            <p className="mb-4 text-sm text-muted-foreground">
                {t('knowledge.recentlyUpdatedHint')}
            </p>
            <ul className="grid gap-3 sm:grid-cols-2">
                {recent.map((page) => (
                    <li key={page.id}>
                        <Link
                            href={route('knowledge.show', page.id)}
                            className="block rounded-xl border bg-card p-4 transition-colors hover:border-primary/45"
                        >
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium">{page.title}</span>
                                {page.projectId ? (
                                    <Badge variant="secondary">
                                        {resolveProjectName(page.projectId)}
                                    </Badge>
                                ) : (
                                    <Badge variant="outline">
                                        {t('knowledge.crossWorkspace')}
                                    </Badge>
                                )}
                            </div>
                            <span className="mt-1 block text-xs text-muted-foreground">
                                {formatRelativeDate(page.updatedAt)}
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** Landing content of the index when no page is open and no search runs. */
export function IndexEmptyStates({ pages, projectFilter, projects, openCreating }: IndexEmptyStatesProps) {
    const { t } = useTranslation();

    return projectFilter ? (
        <div className="rounded-xl border border-dashed px-4 py-12 text-center">
            <BookOpen
                className="mx-auto size-10 text-muted-foreground/50"
                aria-hidden
            />
            <p className="mt-3 font-medium">{t('knowledge.noPageSelected')}</p>
            <p className="mt-1 text-sm text-muted-foreground">
                {t('knowledge.noPageSelectedHint')}
            </p>
            <Button size="sm" className="mt-4" onClick={() => openCreating()}>
                <Plus aria-hidden />
                {t('knowledge.newPage')}
            </Button>
        </div>
    ) : pages.length > 0 ? (
        // No scope chosen: real content instead of a passive
        // empty state — the five most recently touched pages.
        <div>
            <RecentlyUpdated
                pages={pages}
                projectName={(projectId) => projectName(projects, projectId)}
            />
            <Button size="sm" className="mt-6" onClick={() => openCreating()}>
                <Plus aria-hidden />
                {t('knowledge.newPage')}
            </Button>
        </div>
    ) : (
        <div className="rounded-xl border border-dashed px-4 py-12 text-center">
            <BookOpen
                className="mx-auto size-10 text-muted-foreground/50"
                aria-hidden
            />
            <p className="mt-3 font-medium">{t('knowledge.noPages')}</p>
            <p className="mt-1 text-sm text-muted-foreground">
                {t('knowledge.noPagesHint')}
            </p>
            <Button size="sm" className="mt-4" onClick={() => openCreating()}>
                <Plus aria-hidden />
                {t('knowledge.newPage')}
            </Button>
        </div>
    );
}
