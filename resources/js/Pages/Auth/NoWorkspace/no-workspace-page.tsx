import GuestLayout from '@/layouts/guest-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { NoWorkspaceCard } from './components/no-workspace-card';

/** Landing screen of an account that belongs to no workspace yet: what
 *  happened, how to get in (an invitation) and a way out. Everything comes
 *  from the shared props. */
export default function NoWorkspace() {
    const { t } = useTranslation();
    const { auth } = usePage<PageSharedProps>().props;

    return (
        <GuestLayout>
            <Head title={t('auth.noWorkspace.title')} />
            <NoWorkspaceCard email={auth.user?.email ?? ''} canCreateWorkspace={auth.canCreateWorkspace} />
        </GuestLayout>
    );
}
