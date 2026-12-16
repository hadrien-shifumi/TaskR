import { FlashBanner } from '@/components/flash-banner';
import { KnowledgeSidebar } from '@/components/knowledge-sidebar';
import { Button } from '@/components/ui/button';
import type { DiffSide } from '@/components/version-diff';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { VersionsCompareDialog } from './components/versions-compare-dialog';
import { VersionsListSection } from './components/versions-list-section';
import { VersionsPreviewDialog } from './components/versions-preview-dialog';
import { VersionsRestoreDialog } from './components/versions-restore-dialog';
import type { PageProps, VersionItem } from './versions-types';

/** Version history of a knowledge page: sidebar navigation, the history
 *  list and the compare / preview / restore dialogs. */
export default function KnowledgeVersions() {
    const { page, versions, pages, projects } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    const [versionToRestore, setVersionToRestore] = useState<VersionItem | null>(null);
    const [versionToPreview, setVersionToPreview] = useState<VersionItem | null>(null);

    // Version comparison: two picks (defaults = the two most recent), the
    // unified diff renders in the same dialog once both bodies arrived.
    const [compareOpen, setCompareOpen] = useState(false);
    const [fromVersionId, setFromVersionId] = useState<string | null>(null);
    const [toVersionId, setToVersionId] = useState<string | null>(null);
    const [comparison, setComparison] = useState<{ from: DiffSide; to: DiffSide } | null>(null);
    const [loadingComparison, setLoadingComparison] = useState(false);

    const fetchComparison = (fromId: string, toId: string) => {
        setComparison(null);
        setLoadingComparison(true);

        fetch(route('knowledge.versions.compare', { page: page.id, from: fromId, to: toId }), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then((res) => {
                if (!res.ok) throw new Error('Failed to load comparison');
                return res.json();
            })
            .then((data: { from: DiffSide; to: DiffSide }) => {
                setComparison(data);
                setLoadingComparison(false);
            })
            .catch(() => setLoadingComparison(false));
    };

    /** Opens the compare dialog: the clicked version against the one just before it. */
    const openCompare = (version: VersionItem) => {
        const index = versions.findIndex((candidate) => candidate.id === version.id);
        const previous = versions[index + 1] ?? version;

        setFromVersionId(previous.id);
        setToVersionId(version.id);
        setComparison(null);
        setCompareOpen(true);
        fetchComparison(previous.id, version.id);
    };

    const changeComparison = (side: 'from' | 'to', versionId: string) => {
        const nextFrom = side === 'from' ? versionId : fromVersionId;
        const nextTo = side === 'to' ? versionId : toVersionId;

        if (!nextFrom || !nextTo) {
            return;
        }

        if (side === 'from') {
            setFromVersionId(versionId);
        } else {
            setToVersionId(versionId);
        }
        fetchComparison(nextFrom, nextTo);
    };

    return (
        <AppLayout
            title={t('knowledge.versions.title')}
            subtitle={workspace?.name}
            actions={
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => router.get(route('knowledge.show', page.id))}
                >
                    <ArrowLeft aria-hidden />
                    {t('common.back')}
                </Button>
            }
        >
            <Head title={t('knowledge.versions.title')} />

            <FlashBanner />

            <div className="grid items-start gap-6 lg:grid-cols-[22rem_1fr]">
                <KnowledgeSidebar
                    pages={pages}
                    projects={projects}
                    selectedId={page.id}
                    projectFilter={page.projectId ?? 'transverse'}
                />

                <div className="min-w-0">
                    <VersionsListSection
                        page={page}
                        versions={versions}
                        projects={projects}
                        onCompare={openCompare}
                        onPreview={setVersionToPreview}
                        onRestore={setVersionToRestore}
                    />
                </div>
            </div>

            <VersionsCompareDialog
                open={compareOpen}
                versions={versions}
                fromVersionId={fromVersionId}
                toVersionId={toVersionId}
                comparison={comparison}
                loadingComparison={loadingComparison}
                onOpenChange={(open) => {
                    if (!open) {
                        setCompareOpen(false);
                        setComparison(null);
                    }
                }}
                onSideChange={changeComparison}
            />

            <VersionsRestoreDialog
                version={versionToRestore}
                pageId={page.id}
                onDismiss={() => setVersionToRestore(null)}
            />

            <VersionsPreviewDialog
                version={versionToPreview}
                pageId={page.id}
                onDismiss={() => setVersionToPreview(null)}
            />
        </AppLayout>
    );
}
