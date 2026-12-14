import type { MilestoneCard } from '@/types';
import { useTranslation } from 'react-i18next';
import type { MilestoneTreeRow } from '../milestones-types';
import { MilestonesRow } from './milestones-row';

type MilestonesListProps = {
    rows: MilestoneTreeRow[];
    canContribute: boolean;
    canManage: boolean;
    onEdit: (milestone: MilestoneCard) => void;
    onDelete: (milestone: MilestoneCard) => void;
    onSetParent: (milestone: MilestoneCard) => void;
};

/** Bordered milestone tree, or its empty state when the project has no
 *  milestone yet. */
export function MilestonesList({
    rows,
    canContribute,
    canManage,
    onEdit,
    onDelete,
    onSetParent,
}: MilestonesListProps) {
    const { t } = useTranslation();

    return (
        <div className="overflow-hidden rounded-xl border bg-card" data-test="milestones-list">
            {rows.length > 0 ? (
                <ul className="divide-y">
                    {rows.map(({ milestone, depth }) => (
                        <MilestonesRow
                            key={milestone.id}
                            milestone={milestone}
                            depth={depth}
                            canContribute={canContribute}
                            canManage={canManage}
                            onEdit={onEdit}
                            onDelete={onDelete}
                            onSetParent={onSetParent}
                        />
                    ))}
                </ul>
            ) : (
                <p
                    className="px-5 py-6 text-center text-sm text-muted-foreground"
                    data-test="milestones-empty"
                >
                    {t('milestones.empty')}
                </p>
            )}
        </div>
    );
}
