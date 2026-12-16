import { FlashBanner } from '@/components/flash-banner';
import { Button } from '@/components/ui/button';
import { SettingsShell } from '@/components/settings-shell';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { TemplateFormDialog } from './components/templates-form-dialog';
import { TemplatesTable } from './components/templates-table';
import type { PageProps, TemplateRow } from './templates-types';

/** Workspace issue templates (settings): the table plus the create/edit
 *  dialog, opened from the pagebar button or a row menu. */
export default function Templates() {
    const { templates, labels } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const isOwner = workspace?.role === 'owner';
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<TemplateRow | null>(null);

    const remove = (template: TemplateRow) => {
        if (!window.confirm(t('templatesPage.deleteConfirm', { name: template.name }))) return;
        router.delete(route('templates.destroy', template.id));
    };

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell
                title={t('settings.sections.templates')}
                description={t('templatesPage.description')}
                actions={
                    <Button size="sm" onClick={() => setCreating(true)}>
                        {t('templatesPage.newTemplate')}
                    </Button>
                }
            >
                <Head title={t('settings.sections.templates')} />

                <FlashBanner />

                <TemplatesTable
                    templates={templates}
                    isOwner={isOwner}
                    onEdit={setEditing}
                    onDelete={remove}
                />

                <TemplateFormDialog
                    open={creating || editing !== null}
                    template={editing}
                    labels={labels}
                    onClose={() => {
                        setCreating(false);
                        setEditing(null);
                    }}
                />
            </SettingsShell>
        </AppLayout>
    );
}
