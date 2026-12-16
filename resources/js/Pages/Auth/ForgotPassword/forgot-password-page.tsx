import { AuthCard } from '@/components/auth-card';
import GuestLayout from '@/layouts/guest-layout';
import { Head, Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ForgotPasswordForm } from './components/forgot-password-form';

export default function ForgotPassword() {
    const { t } = useTranslation();

    return (
        <GuestLayout>
            <Head title={t('auth.forgot.title')} />
            <AuthCard
                title={t('auth.forgot.title')}
                description={t('auth.forgot.subtitle')}
                footer={
                    <p className="mt-4 text-center text-sm text-muted-foreground">
                        <Link href={route('login')} className="font-medium text-foreground hover:underline">
                            {t('auth.forgot.backToLogin')}
                        </Link>
                    </p>
                }
            >
                <ForgotPasswordForm />
            </AuthCard>
        </GuestLayout>
    );
}
