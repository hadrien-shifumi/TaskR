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
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { MoreHorizontal, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { formatMonthYear } from '@/lib/format-date';
import { MENU_TRIGGER_CLASS, roleLabel } from '../members-methods';
import type { ProjectMemberRow } from '../members-types';

type MembersTableProps = {
    members: ProjectMemberRow[];
    /** Roles a manager may give to the rows it can manage. */
    assignableRoles: string[];
    onUpdateRole: (member: ProjectMemberRow, role: string) => void;
    onRemove: (member: ProjectMemberRow) => void;
};

/** The project roster: member identity, role, join date and row actions. */
export function MembersTable({ members, assignableRoles, onUpdateRole, onRemove }: MembersTableProps) {
    const { t } = useTranslation();

    return (
        <div className="overflow-hidden rounded-xl border bg-card">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Member</TableHead>
                        <TableHead>Role</TableHead>
                        <TableHead>Joined</TableHead>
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
                                <Badge
                                    variant="secondary"
                                    className="rounded-full bg-secondary text-muted-foreground"
                                >
                                    {roleLabel(member.role, t)}
                                </Badge>
                            </TableCell>
                            <TableCell className="text-sm text-muted-foreground">
                                {member.joinedAt ? formatMonthYear(member.joinedAt) : '—'}
                            </TableCell>
                            <TableCell>
                                {member.role !== 'owner' && member.canManageRow ? (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger
                                            aria-label={`Actions for ${member.name}`}
                                            className={MENU_TRIGGER_CLASS}
                                        >
                                            <MoreHorizontal className="size-4" aria-hidden />
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuGroup>
                                                {assignableRoles
                                                    .filter((role) => role !== member.role)
                                                    .map((role) => (
                                                        <DropdownMenuItem
                                                            key={role}
                                                            onClick={() => onUpdateRole(member, role)}
                                                        >
                                                            Set as {roleLabel(role, t)}
                                                        </DropdownMenuItem>
                                                    ))}
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem
                                                    variant="destructive"
                                                    onClick={() => onRemove(member)}
                                                >
                                                    <Trash2 aria-hidden />
                                                    Remove from project
                                                </DropdownMenuItem>
                                            </DropdownMenuGroup>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                ) : null}
                            </TableCell>
                        </TableRow>
                    ))}
                    {members.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={4} className="py-6 text-center text-muted-foreground">
                                No members in this project yet.
                            </TableCell>
                        </TableRow>
                    ) : null}
                </TableBody>
            </Table>
        </div>
    );
}
