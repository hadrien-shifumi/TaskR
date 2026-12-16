import GuestLayout from '@/layouts/guest-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageProps } from './accept-invitation-types';
import { AcceptInvitationCard } from './components/accept-invitation-card';

/** Guest landing page for an invitation link: the acceptance itself happens
 * after login, which is forwarded the acceptance URL as return target. A
 *  person without account signs in through the invitation-bound sign-up
 *  when the instance offers one (registerUrl). */
export default function AcceptInvitation() {
    const { invitation } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <GuestLayout>
            <Head title={t('auth.invitation.joinTitle', { workspace: invitation.workspaceName })} />
            <AcceptInvitationCard invitation={invitation} />
        </GuestLayout>
    );
}
