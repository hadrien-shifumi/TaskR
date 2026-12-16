import { Avatar } from '@/components/issue-badges';
import { Badge } from '@/components/ui/badge';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { router, usePage } from '@inertiajs/react';
import { Crown, MoreHorizontal, Send, Trash2, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { MENU_TRIGGER_CLASS, formatJoined } from '../members-methods';
import type { InvitationRow, MemberRow } from '../members-types';

type MembersTableProps = {
    members: MemberRow[];
    invitations: InvitationRow[];
    isOwner: boolean;
    onTransfer: (member: MemberRow) => void;
};

/** Members and pending invitations table: inline role switching for the
 *  owner, row action menus (transfer, removal, resend, cancel) and the
 *  empty state. */
export function MembersTable({ members, invitations, isOwner, onTransfer }: MembersTableProps) {
    const { workspace, auth } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    const remove = (member: MemberRow) => {
        if (!window.confirm(t('membersPage.removeConfirm', { name: member.name }))) return;
        router.delete(route('workspaces.members.destroy', [workspace?.id, member.id]));
    };

    // The owner alone flips Member ↔ Guest; the server enforces it again.
    const changeRole = (member: MemberRow, role: 'member' | 'guest') => {
        if (member.role === role) return;
        router.patch(
            route('workspaces.members.update', [workspace?.id, member.id]),
            { role },
            { preserveScroll: true },
        );
    };

    const resend = (invitation: InvitationRow) => {
        router.post(route('workspaces.invitations.resend', [workspace?.id, invitation.id]));
    };

    const cancel = (invitation: InvitationRow) => {
        if (!window.confirm(t('membersPage.cancelConfirm', { email: invitation.email }))) return;
        router.delete(route('workspaces.invitations.destroy', [workspace?.id, invitation.id]));
    };

    return (
        <div className="overflow-hidden rounded-xl border bg-card">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('membersPage.columnMember')}</TableHead>
                        <TableHead>{t('membersPage.columnRole')}</TableHead>
                        <TableHead>{t('membersPage.columnStatus')}</TableHead>
                        <TableHead className="w-16" />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {members.map((member) => (
                        <TableRow key={member.id}>
                            <TableCell>
                                <div className="flex items-center gap-2.5">
                                    <span className={member.role === 'owner' ? '' : 'grayscale'}>
                                        <Avatar name={member.name} />
                                    </span>
                                    <div className="min-w-0">
                                        <p className="font-medium">{member.name}</p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {member.email}
                                        </p>
                                    </div>
                                </div>
                            </TableCell>
                            <TableCell>
                                {isOwner && member.role !== 'owner' ? (
                                    <Select
                                        value={member.role}
                                        onValueChange={(v) => {
                                            if (v !== 'member' && v !== 'guest') return;
                                            changeRole(member, v);
                                        }}
                                    >
                                        <SelectTrigger
                                            aria-label={t('membersPage.roleAria', { name: member.name })}
                                            className="h-8 w-32"
                                        >
                                            <SelectValue>
                                                {t(`layout.roles.${member.role}`)}
                                            </SelectValue>
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="member">{t('layout.roles.member')}</SelectItem>
                                            <SelectItem value="guest">{t('layout.roles.guest')}</SelectItem>
                                        </SelectContent>
                                    </Select>
                                ) : (
                                    <Badge variant="secondary" className="rounded-full bg-secondary text-muted-foreground">
                                        {t(`layout.roles.${member.role}`)}
                                    </Badge>
                                )}
                            </TableCell>
                            <TableCell className="text-sm text-muted-foreground">
                                {t('membersPage.memberSince', { date: formatJoined(member.joinedAt) })}
                            </TableCell>
                            <TableCell>
                                {isOwner && auth.user?.id !== member.id ? (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger
                                            aria-label={`Actions for ${member.name}`}
                                            className={MENU_TRIGGER_CLASS}
                                        >
                                            <MoreHorizontal className="size-4" aria-hidden />
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuGroup>
                                                <DropdownMenuItem onClick={() => onTransfer(member)}>
                                                    <Crown aria-hidden />
                                                    {t('membersPage.transferOwnership')}
                                                </DropdownMenuItem>
                                            </DropdownMenuGroup>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuGroup>
                                                <DropdownMenuItem variant="destructive" onClick={() => remove(member)}>
                                                    <Trash2 aria-hidden />
                                                    {t('membersPage.removeFromWorkspace')}
                                                </DropdownMenuItem>
                                            </DropdownMenuGroup>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                ) : null}
                            </TableCell>
                        </TableRow>
                    ))}
                    {invitations.map((invitation) => (
                        <TableRow key={invitation.id} data-test={`invitation-row-${invitation.email}`}>
                            <TableCell>
                                <div className="flex items-center gap-2.5">
                                    <span className="opacity-50 grayscale">
                                        <Avatar name={invitation.email} />
                                    </span>
                                    <div className="min-w-0">
                                        <p className="font-medium text-muted-foreground">
                                            {invitation.email}
                                        </p>
                                        {invitation.projects.length > 0 ? (
                                            <p className="truncate text-xs text-muted-foreground">
                                                {invitation.projects
                                                    .map((project) => `${project.name} · ${t(`layout.roles.${project.role}`)}`)
                                                    .join(' · ')}
                                            </p>
                                        ) : null}
                                    </div>
                                </div>
                            </TableCell>
                            <TableCell>
                                <Badge variant="secondary" className="rounded-full bg-secondary text-muted-foreground">
                                    {t(`layout.roles.${invitation.role}`)}
                                </Badge>
                            </TableCell>
                            <TableCell>
                                <Badge
                                    variant="secondary"
                                    className={`rounded-full ${
                                        invitation.status === 'sent'
                                            ? 'bg-success/10 text-success-strong'
                                            : 'bg-warning/10 text-warning'
                                    }`}
                                >
                                    {invitation.status === 'sent' ? (
                                        <span className="size-1.5 rounded-full bg-current" />
                                    ) : null}
                                    {invitation.status === 'sent'
                                        ? t('membersPage.invitationSent')
                                        : t('membersPage.expired')}
                                </Badge>
                            </TableCell>
                            <TableCell>
                                {isOwner ? (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger
                                            aria-label={t('membersPage.invitationAria', { email: invitation.email })}
                                            className={MENU_TRIGGER_CLASS}
                                        >
                                            <MoreHorizontal className="size-4" aria-hidden />
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuGroup>
                                                <DropdownMenuItem onClick={() => resend(invitation)}>
                                                    <Send aria-hidden />
                                                    {t('membersPage.resend')}
                                                </DropdownMenuItem>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem variant="destructive" onClick={() => cancel(invitation)}>
                                                    <X aria-hidden />
                                                    {t('membersPage.cancelInvitation')}
                                                </DropdownMenuItem>
                                            </DropdownMenuGroup>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                ) : null}
                            </TableCell>
                        </TableRow>
                    ))}
                    {members.length === 0 && invitations.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={4} className="py-6 text-center text-muted-foreground">
                                {t('membersPage.noMembers')}
                            </TableCell>
                        </TableRow>
                    ) : null}
                </TableBody>
            </Table>
        </div>
    );
}
