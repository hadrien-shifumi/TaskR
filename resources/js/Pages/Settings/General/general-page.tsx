import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import type { PageProps } from './general-types';
import { GeneralSettingsForm } from './components/general-settings-form';

export default function General() {
    const { parentsAsContainers } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const isOwner = workspace?.role === 'owner';

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell
                title={t('settings.generalTitle')}
                description={t('settings.generalDescription')}
            >
                <Head title={t('settings.sections.general')} />

                <FlashBanner />

                <GeneralSettingsForm parentsAsContainers={parentsAsContainers} isOwner={isOwner} />
            </SettingsShell>
        </AppLayout>
    );
}
