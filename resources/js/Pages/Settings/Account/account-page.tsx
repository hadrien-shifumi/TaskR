import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import AppLayout from '@/layouts/app-layout';
import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { AccountPasswordForm } from './components/account-password-form';
import { AccountSecurityHint } from './components/account-security-hint';

export default function Account() {
    const { t } = useTranslation();

    return (
        <AppLayout title={t('settings.sections.account')}>
            <SettingsShell
                title={t('settings.sections.account')}
                description={t('accountPage.description')}
                memberReadOnly={false}
            >
                <Head title={t('settings.sections.account')} />

                <FlashBanner data-test="account-flash" />

                <AccountSecurityHint />

                <AccountPasswordForm />
            </SettingsShell>
        </AppLayout>
    );
}
