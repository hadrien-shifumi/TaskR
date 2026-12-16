import AppLayout from '@/layouts/app-layout';
import { FlashBanner } from '@/components/flash-banner';
import { Head, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageProps, TrashedPage } from './trash-types';
import { TrashDeleteDialog } from './components/trash-delete-dialog';
import { TrashRestoreDialog } from './components/trash-restore-dialog';
import { TrashTable } from './components/trash-table';

export default function KnowledgeTrash() {
    const { trashedPages } = usePage<PageProps>().props;
    const { t } = useTranslation();

    const [pageToRestore, setPageToRestore] = useState<TrashedPage | null>(null);
    const [pageToDelete, setPageToDelete] = useState<TrashedPage | null>(null);

    return (
        <AppLayout
            title={
                <span className="flex items-center gap-2.5">
                    <Trash2 className="size-4.5" aria-hidden />
                    {t('knowledge.trash.title')}
                    <span className="rounded-full bg-secondary px-2 py-0.5 font-mono text-[11px] text-muted-foreground tabular-nums">
                        {trashedPages.length}
                    </span>
                </span>
            }
        >
            <Head title={t('knowledge.trash.title')} />

            <FlashBanner />

            <p className="mb-4 text-sm text-muted-foreground">
                {t('knowledge.trash.description')}
            </p>

            {trashedPages.length === 0 ? (
                <div className="flex flex-col items-center justify-center rounded-xl border border-dashed px-4 py-12 text-center">
                    <Trash2 className="size-8 text-muted-foreground" aria-hidden />
                    <p className="mt-3 font-medium">{t('knowledge.trash.empty')}</p>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {t('knowledge.trash.emptyHint')}
                    </p>
                </div>
            ) : (
                <TrashTable
                    pages={trashedPages}
                    onRestore={setPageToRestore}
                    onForceDelete={setPageToDelete}
                />
            )}

            <TrashRestoreDialog page={pageToRestore} onClose={() => setPageToRestore(null)} />

            <TrashDeleteDialog page={pageToDelete} onClose={() => setPageToDelete(null)} />
        </AppLayout>
    );
}
