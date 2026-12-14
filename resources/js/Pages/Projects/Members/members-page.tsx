import { BackButton } from '@/components/back-button';
import { FlashBanner } from '@/components/flash-banner';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { UserPlus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageProps, ProjectMemberRow } from './members-types';
import { MembersAddDialog } from './components/members-add-dialog';
import { MembersTable } from './components/members-table';

/** The project roster: who belongs to the project and with which role. */
export default function Members() {
    const { project, members, availableMembers, canManage, assignableRoles } = usePage<PageProps>().props;
    const { t } = useTranslation();

    const [onboarding, setOnboarding] = useState(false);

    const remove = (member: ProjectMemberRow) => {
        if (!window.confirm(`Remove ${member.name} from the project?`)) return;
        router.delete(route('projects.members.destroy', [project.id, member.id]));
    };

    const updateRole = (member: ProjectMemberRow, role: string) => {
        router.patch(route('projects.members.update', [project.id, member.id]), {
            role,
        });
    };

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.index')} />
            }
            title={project.name}
            subtitle="Project members"
            actions={
                canManage ? (
                    <Button size="sm" onClick={() => setOnboarding(true)}>
                        <UserPlus className="size-3.5" aria-hidden />
                        Add member
                    </Button>
                ) : null
            }
        >
            <Head title={`Members — ${project.name}`} />

            <FlashBanner className="break-all" />

            <MembersTable
                members={members}
                assignableRoles={assignableRoles}
                onUpdateRole={updateRole}
                onRemove={remove}
            />

            <MembersAddDialog
                open={onboarding}
                onOpenChange={setOnboarding}
                projectId={project.id}
                availableMembers={availableMembers}
                assignableRoles={assignableRoles}
            />
        </AppLayout>
    );
}
