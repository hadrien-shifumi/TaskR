import { AuthCard } from '@/components/auth-card';
import { AuthTabs } from '@/components/auth-tabs';
import { FlashBanner } from '@/components/flash-banner';
import GuestLayout from '@/layouts/guest-layout';
import { readRedirectTarget } from '@/lib/auth-redirect';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { LoginForm } from './components/login-form';

export default function Login() {
    const { t } = useTranslation();
    // The sign-up tab follows the instance's opening: offered on a public
    // instance, absent on a private one as soon as it has an account.
    const { canRegister } = usePage<PageSharedProps>().props.auth;
    // Guest pages (invitations…) hand their return target over as a query
    // parameter; the login POST forwards it so the responder can send the
    // user back where they came from (same-app paths only, guarded server-side).
    const redirect = readRedirectTarget(usePage().url);

    return (
        <GuestLayout>
            <Head title={t('auth.login.title')} />
            <AuthCard
                top={
                    <>
                        {canRegister ? <AuthTabs active="login" redirect={redirect} /> : null}
                        <FlashBanner data-test="login-flash" />
                    </>
                }
                title={t('auth.login.welcome')}
                description={t('auth.login.subtitle')}
            >
                <LoginForm redirect={redirect} />
            </AuthCard>
        </GuestLayout>
    );
}
