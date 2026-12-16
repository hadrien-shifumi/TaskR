import { MilestoneFormDialog } from '@/components/milestone-form-dialog';
import { MilestoneDeleteDialog } from '@/components/milestone-delete-dialog';
import { MilestoneSetParentDialog } from '@/components/milestone-set-parent-dialog';
import { MilestoneStateBadge, milestoneState } from '@/components/milestone-badges';
import { FlashBanner } from '@/components/flash-banner';
import { BackButton } from '@/components/back-button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { MilestoneCard } from '@/types';
import { MilestoneChildren } from './components/show-children';
import { MilestoneFiche } from './components/show-fiche';
import { MilestoneIssues } from './components/show-issues';
import type { PageProps } from './show-types';

/**
 * Detail page of a milestone: the fiche (dates, state, progression),
 * the attached issues with their status, and the sub-milestones. The
 * action menu mirrors the Échéances tab — edition, close and parent
 * for every project member, deletion for the managers only.
 */
export default function Show() {
    const { milestone, project, canContribute, canManage } = usePage<PageProps>().props;
    const { t } = useTranslation();

    const [editing, setEditing] = useState(false);
    const [deleting, setDeleting] = useState<MilestoneCard | null>(null);
    const [settingParent, setSettingParent] = useState(false);

    const state = milestoneState(milestone);

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.milestones', project.id)} />
            }
            title={
                <>
                    <span>{milestone.title}</span>
                    <MilestoneStateBadge state={state} />
                </>
            }
            subtitle={project.name}
            actions={
                canContribute || canManage ? (
                    <DropdownMenu>
                        <DropdownMenuTrigger
                            aria-label={t('milestones.actionsFor', { name: milestone.title })}
                            data-test="milestone-actions"
                            className="grid size-7 place-items-center rounded-lg text-muted-foreground outline-none hover:bg-accent hover:text-foreground"
                        >
                            <MoreHorizontal className="size-4" aria-hidden />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuGroup>
                                {canContribute ? (
                                    <>
                                        <DropdownMenuItem
                                            data-test="milestone-edit"
                                            onClick={() => setEditing(true)}
                                        >
                                            {t('common.edit')}
                                        </DropdownMenuItem>
                                        {milestone.completedAt === null ? (
                                            <DropdownMenuItem
                                                data-test="milestone-close"
                                                onClick={() => router.post(route('milestones.close', milestone.id))}
                                            >
                                                {t('milestones.close')}
                                            </DropdownMenuItem>
                                        ) : null}
                                        <DropdownMenuItem
                                            data-test="milestone-set-parent"
                                            onClick={() => setSettingParent(true)}
                                        >
                                            {t('milestones.setParent')}
                                        </DropdownMenuItem>
                                    </>
                                ) : null}
                                {canManage ? (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            variant="destructive"
                                            data-test="milestone-delete"
                                            onClick={() => setDeleting(milestone)}
                                        >
                                            {t('common.delete')}
                                        </DropdownMenuItem>
                                    </>
                                ) : null}
                            </DropdownMenuGroup>
                        </DropdownMenuContent>
                    </DropdownMenu>
                ) : null
            }
        >
            <Head title={t('milestones.detailHeadTitle', { title: milestone.title })} />

            <FlashBanner />

            <MilestoneFiche milestone={milestone} />

            <div className="grid items-start gap-7 lg:grid-cols-[1fr_320px]">
                <MilestoneIssues issues={milestone.issues} />
                <MilestoneChildren childMilestones={milestone.children} />
            </div>

            <MilestoneFormDialog
                open={editing}
                onClose={() => setEditing(false)}
                project={{ id: project.id, name: project.name }}
                milestone={milestone}
            />
            <MilestoneDeleteDialog milestone={deleting} onClose={() => setDeleting(null)} />
            <MilestoneSetParentDialog
                milestone={milestone}
                currentTitle={milestone.parent?.title ?? null}
                open={settingParent}
                onClose={() => setSettingParent(false)}
            />
        </AppLayout>
    );
}
