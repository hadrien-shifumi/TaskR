import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { MembersInviteDialog } from './components/members-invite-dialog';
import { MembersTable } from './components/members-table';
import { MembersTransferDialog } from './components/members-transfer-dialog';
import type { MemberRow, PageProps } from './members-types';

/** Workspace members settings: the members + invitations table, the invite
 *  dialog and the ownership transfer dialog reachable from the row menus. */
export default function Members() {
    const { members, invitations, projects } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const isOwner = workspace?.role === 'owner';
    const [inviting, setInviting] = useState(false);
    const [transferring, setTransferring] = useState<MemberRow | null>(null);

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell
                title={t('membersPage.title')}
                description={t('membersPage.description')}
                actions={
                    <Button size="sm" onClick={() => setInviting(true)}>
                        {t('membersPage.invite')}
                    </Button>
                }
            >
                <Head title={t('settings.sections.members')} />

                <FlashBanner className="break-all" />

                <MembersTable
                    members={members}
                    invitations={invitations}
                    isOwner={isOwner}
                    onTransfer={setTransferring}
                />

                <p className="mt-3 text-sm text-muted-foreground">
                    {t('membersPage.notePrefix')} <strong>{t('membersPage.memberWord')}</strong>{' '}
                    {t('membersPage.noteSuffix')}
                </p>

                <MembersInviteDialog
                    open={inviting}
                    projects={projects}
                    onClose={() => setInviting(false)}
                />

                <MembersTransferDialog member={transferring} onClose={() => setTransferring(null)} />
            </SettingsShell>
        </AppLayout>
    );
}
