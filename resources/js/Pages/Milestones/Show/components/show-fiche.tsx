import { MilestoneWindow, milestoneState } from '@/components/milestone-badges';
import { MilestoneProgress } from '@/components/milestone-progress';
import { Link } from '@inertiajs/react';
import { formatDate } from '@/lib/format-date';
import { useTranslation } from 'react-i18next';
import type { MilestoneDetail } from '../show-types';

type MilestoneFicheProps = {
    milestone: MilestoneDetail;
};

/** The fiche: dates window, close date, creator, description, parent
 *  link and the progression gauge. */
export function MilestoneFiche({ milestone }: MilestoneFicheProps) {
    const { t } = useTranslation();

    const state = milestoneState(milestone);

    return (
        <div className="mb-7 grid gap-2 border-b pb-6">
            <div className="flex flex-wrap items-center gap-3">
                <MilestoneWindow milestone={milestone} />
                {milestone.completedAt !== null ? (
                    <span className="text-xs text-muted-foreground">
                        {t('milestones.closedOn', { date: formatDate(milestone.completedAt) })}
                    </span>
                ) : null}
                {milestone.creatorName ? (
                    <span className="text-xs text-muted-foreground">
                        {t('milestones.createdBy', { name: milestone.creatorName })}
                    </span>
                ) : null}
            </div>
            {milestone.description ? (
                <p className="max-w-[62ch] text-[15px] text-muted-foreground">{milestone.description}</p>
            ) : null}
            {milestone.parent !== null ? (
                <p className="text-sm text-muted-foreground">
                    {t('milestones.parentTitle')}{' '}
                    <Link
                        href={route('milestones.show', milestone.parent.id)}
                        className="text-primary hover:underline"
                    >
                        {milestone.parent.title}
                    </Link>
                </p>
            ) : null}
            <MilestoneProgress milestone={milestone} overdue={state === 'overdue'} gaugeClassName="w-40" />
        </div>
    );
}
