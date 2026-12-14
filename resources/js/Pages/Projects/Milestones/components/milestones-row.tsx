import { MilestoneStateBadge, MilestoneWindow, milestoneState } from '@/components/milestone-badges';
import { MilestoneProgress } from '@/components/milestone-progress';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { MilestoneCard } from '@/types';
import { milestoneRowIndent } from '../milestones-methods';
import { MilestonesRowActions } from './milestones-row-actions';

type MilestonesRowProps = {
    milestone: MilestoneCard;
    depth: number;
    canContribute: boolean;
    canManage: boolean;
    onEdit: (milestone: MilestoneCard) => void;
    onDelete: (milestone: MilestoneCard) => void;
    onSetParent: (milestone: MilestoneCard) => void;
};

/** One milestone row of the tree: title, state, date window, issue
 *  progression, creator and the roster-based actions. */
export function MilestonesRow({
    milestone,
    depth,
    canContribute,
    canManage,
    onEdit,
    onDelete,
    onSetParent,
}: MilestonesRowProps) {
    const { t } = useTranslation();

    return (
        <li
            data-test="milestone-row"
            className="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-3 hover:bg-accent/40"
            style={{ paddingLeft: milestoneRowIndent(depth) }}
        >
            <Link
                href={route('milestones.show', milestone.id)}
                className="min-w-0 flex-1 truncate text-sm font-medium hover:text-primary"
                data-test="milestone-title-link"
            >
                {milestone.title}
            </Link>
            <MilestoneStateBadge state={milestoneState(milestone)} />
            <MilestoneWindow milestone={milestone} />
            <MilestoneProgress
                milestone={milestone}
                overdue={milestoneState(milestone) === 'overdue'}
                className="gap-2"
                gaugeClassName="w-16"
            />
            {milestone.creatorName ? (
                <span className="hidden text-xs text-muted-foreground sm:inline">
                    {t('milestones.createdBy', { name: milestone.creatorName })}
                </span>
            ) : null}
            {canContribute || canManage ? (
                <MilestonesRowActions
                    milestone={milestone}
                    canContribute={canContribute}
                    canManage={canManage}
                    onEdit={onEdit}
                    onDelete={onDelete}
                    onSetParent={onSetParent}
                />
            ) : null}
        </li>
    );
}
