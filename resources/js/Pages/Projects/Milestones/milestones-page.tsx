import { BackButton } from '@/components/back-button';
import { FlashBanner } from '@/components/flash-banner';
import { milestoneTree } from '@/components/milestone-badges';
import { MilestoneDeleteDialog } from '@/components/milestone-delete-dialog';
import { MilestoneFormDialog } from '@/components/milestone-form-dialog';
import { MilestoneSetParentDialog } from '@/components/milestone-set-parent-dialog';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { MilestoneCard } from '@/types';
import { MilestonesList } from './components/milestones-list';
import type { PageProps } from './milestones-types';

/**
 * Échéances tab of a project: the milestone list rebuilt as an
 * indented tree (parent → children), each row carrying its date
 * window, its state, its issue progression and the roster-based
 * actions — creation, edition, close and parent for every project
 * member, deletion for the managers only.
 */
export default function Milestones() {
    const { project, milestones, canContribute, canManage } = usePage<PageProps>().props;
    const { t } = useTranslation();

    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<MilestoneCard | null>(null);
    const [deleting, setDeleting] = useState<MilestoneCard | null>(null);
    const [settingParent, setSettingParent] = useState<MilestoneCard | null>(null);

    const rows = milestoneTree(milestones);

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.index')} />
            }
            title={project.name}
            actions={
                <>
                    <ProjectViewSwitcher projectId={project.id} active="milestones" />
                    <ProjectMenu project={project} issuesCount={0} />
                    {canContribute ? (
                        <Button size="sm" data-test="milestone-create-open" onClick={() => setCreating(true)}>
                            <Plus className="size-3.5" aria-hidden />
                            {t('milestones.create')}
                        </Button>
                    ) : null}
                </>
            }
        >
            <Head title={t('milestones.headTitle', { name: project.name })} />

            <p className="mb-5 max-w-[62ch] text-[15px] text-muted-foreground">{t('milestones.intro')}</p>

            <FlashBanner />

            <MilestonesList
                rows={rows}
                canContribute={canContribute}
                canManage={canManage}
                onEdit={setEditing}
                onDelete={setDeleting}
                onSetParent={setSettingParent}
            />

            <MilestoneFormDialog
                open={creating}
                onClose={() => setCreating(false)}
                project={{ id: project.id, name: project.name }}
            />
            <MilestoneFormDialog
                open={editing !== null}
                onClose={() => setEditing(null)}
                project={{ id: project.id, name: project.name }}
                milestone={editing}
            />
            <MilestoneDeleteDialog milestone={deleting} onClose={() => setDeleting(null)} />
            {settingParent !== null ? (
                <MilestoneSetParentDialog
                    milestone={settingParent}
                    currentTitle={
                        settingParent.parentId
                            ? milestones.find((milestone) => milestone.id === settingParent.parentId)?.title ?? null
                            : null
                    }
                    open
                    onClose={() => setSettingParent(null)}
                />
            ) : null}
        </AppLayout>
    );
}
