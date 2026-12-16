import { AuthCard } from '@/components/auth-card';
import GuestLayout from '@/layouts/guest-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ResetPasswordForm } from './components/reset-password-form';
import type { PageProps } from './reset-password-types';

export default function ResetPassword() {
    const { token, email } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <GuestLayout>
            <Head title={t('auth.reset.title')} />
            <AuthCard title={t('auth.reset.title')} description={t('auth.reset.subtitle')}>
                <ResetPasswordForm token={token} email={email} />
            </AuthCard>
        </GuestLayout>
    );
}
