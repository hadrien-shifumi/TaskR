import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { DeleteStatusDialog } from './components/delete-status-dialog';
import { StatusFormDialog } from './components/status-form-dialog';
import { StatusesList } from './components/statuses-list';
import type { StatusRow } from './statuses-types';

type PageProps = {
    statuses: StatusRow[];
};

/** Workspace status settings: reorderable list plus the create/edit and delete dialogs. */
export default function Statuses() {
    const { statuses } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const isOwner = workspace?.role === 'owner';
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<StatusRow | null>(null);
    const [deleting, setDeleting] = useState<StatusRow | null>(null);

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell
                title={t('settings.statusesTitle')}
                description={t('settings.statusesDescription')}
                actions={
                    <Button size="sm" onClick={() => setCreating(true)}>
                        {t('settings.newStatus')}
                    </Button>
                }
            >
                <Head title={t('settings.sections.statuses')} />

                <FlashBanner />

                <StatusesList
                    statuses={statuses}
                    isOwner={isOwner}
                    onEdit={(status) => setEditing(status)}
                    onDelete={(status) => setDeleting(status)}
                />

                <StatusFormDialog
                    open={creating || editing !== null}
                    status={editing}
                    onClose={() => {
                        setCreating(false);
                        setEditing(null);
                    }}
                />

                <DeleteStatusDialog
                    status={deleting}
                    statuses={statuses}
                    onClose={() => setDeleting(null)}
                />
            </SettingsShell>
        </AppLayout>
    );
}
