import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { NotificationPreferencesForm } from './components/notifications-preferences-form';
import type { PageProps } from './notifications-types';

export default function Notifications() {
    const { preferences, timezones } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell
                title={t('settings.sections.notifications')}
                description={t('notificationsPage.description')}
                memberReadOnly={false}
            >
                <Head title={t('settings.sections.notifications')} />

                <FlashBanner />

                <NotificationPreferencesForm preferences={preferences} timezones={timezones} />
            </SettingsShell>
        </AppLayout>
    );
}
