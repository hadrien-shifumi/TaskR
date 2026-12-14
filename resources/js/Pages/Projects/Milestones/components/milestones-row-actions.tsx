import { DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { router } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { MilestoneCard } from '@/types';
import { MENU_TRIGGER_CLASS } from '../milestones-methods';

type MilestonesRowActionsProps = {
    milestone: MilestoneCard;
    canContribute: boolean;
    canManage: boolean;
    onEdit: (milestone: MilestoneCard) => void;
    onDelete: (milestone: MilestoneCard) => void;
    onSetParent: (milestone: MilestoneCard) => void;
};

/** Actions dropdown of one milestone row: edition, close and parent for
 *  every project member, deletion for the managers only. */
export function MilestonesRowActions({
    milestone,
    canContribute,
    canManage,
    onEdit,
    onDelete,
    onSetParent,
}: MilestonesRowActionsProps) {
    const { t } = useTranslation();

    const close = () => {
        router.post(route('milestones.close', milestone.id));
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                aria-label={t('milestones.actionsFor', { name: milestone.title })}
                data-test="milestone-actions"
                className={MENU_TRIGGER_CLASS}
            >
                <MoreHorizontal className="size-4" aria-hidden />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuGroup>
                    {canContribute ? (
                        <>
                            <DropdownMenuItem
                                data-test="milestone-edit"
                                onClick={() => onEdit(milestone)}
                            >
                                {t('common.edit')}
                            </DropdownMenuItem>
                            {milestone.completedAt === null ? (
                                <DropdownMenuItem
                                    data-test="milestone-close"
                                    onClick={close}
                                >
                                    {t('milestones.close')}
                                </DropdownMenuItem>
                            ) : null}
                            <DropdownMenuItem
                                data-test="milestone-set-parent"
                                onClick={() => onSetParent(milestone)}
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
                                onClick={() => onDelete(milestone)}
                            >
                                {t('common.delete')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                </DropdownMenuGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
