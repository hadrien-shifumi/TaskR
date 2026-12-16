import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { EmbeddingsProviderForm } from './components/embeddings-provider-form';
import { EmbeddingsStatusCard } from './components/embeddings-status-card';
import type { PageProps } from './embeddings-types';

/** Workspace AI/embeddings settings (settings): the vectorization status
 *  card plus the single shared-provider settings form. */
export default function Embeddings() {
    const { settings, activeProvider, vectorization, requiredDimensions } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const isOwner = workspace?.role === 'owner';

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell title={t('settings.sections.embeddings')} description={t('aiSettings.description')}>
                <Head title={t('settings.sections.embeddings')} />

                <FlashBanner />

                <EmbeddingsStatusCard activeProvider={activeProvider} vectorization={vectorization} isOwner={isOwner} />

                <EmbeddingsProviderForm settings={settings} requiredDimensions={requiredDimensions} isOwner={isOwner} />
            </SettingsShell>
        </AppLayout>
    );
}
