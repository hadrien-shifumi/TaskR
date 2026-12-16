import { AuthCard } from '@/components/auth-card';
import GuestLayout from '@/layouts/guest-layout';
import { Head, Link, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { RegisterFromInvitationForm } from './components/register-from-invitation-form';
import type { PageProps } from './register-from-invitation-types';

/** Sign-up bound to an invitation (private instances): the address is the
 *  invitation's and cannot be changed — the person chooses a name and a
 *  password, then the acceptance replays and lands them in the workspace,
 *  with no personal workspace. */
export default function RegisterFromInvitation() {
    const { invitation } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <GuestLayout>
            <Head title={t('auth.registerFromInvitation.title')} />
            <AuthCard
                title={t('auth.registerFromInvitation.title')}
                description={t('auth.registerFromInvitation.subtitle', { workspace: invitation.workspaceName })}
                footer={
                    <Link
                        href={invitation.acceptUrl}
                        className="mt-4 block text-center text-[13px] font-medium text-muted-foreground hover:text-foreground"
                        data-test="invitation-register-back"
                    >
                        {t('auth.registerFromInvitation.back')}
                    </Link>
                }
            >
                <RegisterFromInvitationForm token={invitation.token} email={invitation.email} />
            </AuthCard>
        </GuestLayout>
    );
}
