import { AuthCard } from '@/components/auth-card';
import GuestLayout from '@/layouts/guest-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageProps } from './invitation-email-mismatch-types';

/** Shown when a signed-in account opens an invitation addressed to another
 * email: nothing was joined, the workspace stays closed. */
export default function InvitationEmailMismatch() {
    const { invitation } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <GuestLayout>
            <Head title={t('auth.invitationMismatch.title')} />
            <AuthCard
                title={t('auth.invitationMismatch.title')}
                description={
                    <span data-test="invitation-mismatch-message">
                        {t('auth.invitationMismatch.message', { email: invitation.email })}
                    </span>
                }
            />
        </GuestLayout>
    );
}
