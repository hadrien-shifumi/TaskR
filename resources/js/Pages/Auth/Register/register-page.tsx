import { AuthCard } from '@/components/auth-card';
import { AuthTabs } from '@/components/auth-tabs';
import GuestLayout from '@/layouts/guest-layout';
import { readRedirectTarget } from '@/lib/auth-redirect';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { RegisterForm } from './components/register-form';

export default function Register() {
    const { t } = useTranslation();
    // Guest pages (invitations…) hand their return target over as a query
    // parameter; the register POST forwards it so the responder can send
    // the user back where they came from (same-app paths only, guarded
    // server-side).
    const redirect = readRedirectTarget(usePage().url);

    return (
        <GuestLayout>
            <Head title={t('auth.register.title')} />
            <AuthCard
                top={<AuthTabs active="register" redirect={redirect} />}
                title={t('auth.register.createAccount')}
                description={t('auth.register.subtitle')}
            >
                <RegisterForm redirect={redirect} />
            </AuthCard>
        </GuestLayout>
    );
}
