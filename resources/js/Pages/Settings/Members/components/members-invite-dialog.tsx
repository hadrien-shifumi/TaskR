import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import type { InviteProject, InviteProjectRole, ProjectOption } from '../members-types';

type MembersInviteDialogProps = {
    open: boolean;
    projects: ProjectOption[];
    onClose: () => void;
};

/** Invite dialog: owns its form state (email, workspace role and the
 *  per-project scope picked from the workspace's projects) and posts to the
 *  invite endpoint; closes and resets on success. */
export function MembersInviteDialog({ open, projects, onClose }: MembersInviteDialogProps) {
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    const inviteForm = useForm<{ email: string; role: 'member' | 'guest'; projects: InviteProject[] }>({
        email: '',
        role: 'member',
        projects: [],
    });

    const toggleProject = (id: string) => {
        inviteForm.setData(
            'projects',
            inviteForm.data.projects.some((p) => p.project_id === id)
                ? inviteForm.data.projects.filter((p) => p.project_id !== id)
                : [...inviteForm.data.projects, { project_id: id, role: 'member' }],
        );
    };

    const setProjectRole = (id: string, role: InviteProjectRole) => {
        inviteForm.setData(
            'projects',
            inviteForm.data.projects.map((p) => (p.project_id === id ? { ...p, role } : p)),
        );
    };

    const roleOfInvitedProject = (id: string): InviteProjectRole =>
        inviteForm.data.projects.find((p) => p.project_id === id)?.role ?? 'member';

    const submitInvite = (e: React.FormEvent) => {
        e.preventDefault();
        inviteForm.post(route('workspaces.invite', workspace?.id), {
            onSuccess: () => {
                onClose();
                inviteForm.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onClose}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('membersPage.inviteTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('membersPage.inviteDescriptionPrefix')} <strong>{t('membersPage.memberWord')}</strong>{' '}
                        {t('membersPage.inviteDescriptionSuffix')}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submitInvite} className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="invite-email">{t('auth.login.email')}</Label>
                        <Input
                            id="invite-email"
                            type="email"
                            placeholder="name@example.com"
                            value={inviteForm.data.email}
                            onChange={(e) => inviteForm.setData('email', e.target.value)}
                            required
                            autoFocus
                            aria-invalid={inviteForm.errors.email ? true : undefined}
                        />
                        {inviteForm.errors.email ? (
                            <p className="text-sm text-destructive">{inviteForm.errors.email}</p>
                        ) : null}
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="invite-role">{t('membersPage.roleLabel')}</Label>
                        <Select
                            value={inviteForm.data.role}
                            onValueChange={(v) => {
                                if (v !== 'member' && v !== 'guest') return;
                                inviteForm.setData('role', v);
                            }}
                        >
                            <SelectTrigger
                                id="invite-role"
                                className="w-full"
                                aria-invalid={inviteForm.errors.role ? true : undefined}
                            >
                                <SelectValue>
                                    {t(`layout.roles.${inviteForm.data.role}`)}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="member">{t('layout.roles.member')}</SelectItem>
                                <SelectItem value="guest">{t('layout.roles.guest')}</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="grid gap-2">
                        <Label>{t('membersPage.scopeLabel')}</Label>
                        <p className="text-sm text-muted-foreground">
                            {inviteForm.data.role === 'guest'
                                ? t('membersPage.scopeHint')
                                : t('membersPage.memberScopeHint')}
                        </p>
                        <div className="grid gap-2">
                            {projects.map((project) => {
                                const selected = inviteForm.data.projects.some(
                                    (p) => p.project_id === project.id,
                                );
                                return (
                                    <div key={project.id} className="flex items-center gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={selected ? 'default' : 'outline'}
                                            aria-pressed={selected}
                                            onClick={() => toggleProject(project.id)}
                                        >
                                            {project.name}
                                        </Button>
                                        {selected ? (
                                            <Select
                                                value={roleOfInvitedProject(project.id)}
                                                onValueChange={(v) => {
                                                    if (v !== 'manager' && v !== 'member' && v !== 'guest') return;
                                                    setProjectRole(project.id, v);
                                                }}
                                            >
                                                <SelectTrigger
                                                    aria-label={t('membersPage.projectRoleAria', {
                                                        name: project.name,
                                                    })}
                                                    className="h-8 w-32"
                                                >
                                                    <SelectValue>
                                                        {t(`layout.roles.${roleOfInvitedProject(project.id)}`)}
                                                    </SelectValue>
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="manager">
                                                        {t('layout.roles.manager')}
                                                    </SelectItem>
                                                    <SelectItem value="member">{t('layout.roles.member')}</SelectItem>
                                                    <SelectItem value="guest">{t('layout.roles.guest')}</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        ) : null}
                                    </div>
                                );
                            })}
                        </div>
                        {projects.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('membersPage.noProjects')}
                            </p>
                        ) : null}
                        {inviteForm.errors.projects ? (
                            <p className="text-sm text-destructive">
                                {inviteForm.errors.projects}
                            </p>
                        ) : null}
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={inviteForm.processing}>
                            {t('membersPage.invite')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
