import { MilestoneStateBadge, milestoneState } from '@/components/milestone-badges';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { MilestoneCard } from '@/types';

type MilestoneChildrenProps = {
    childMilestones: MilestoneCard[];
};

/** The sub-milestones, each with its state badge. */
export function MilestoneChildren({ childMilestones }: MilestoneChildrenProps) {
    const { t } = useTranslation();

    return (
        <section>
            <h2 className="mb-3 text-base font-semibold">{t('milestones.children')}</h2>
            {childMilestones.length > 0 ? (
                <ul className="overflow-hidden rounded-xl border bg-card divide-y" data-test="milestone-children">
                    {childMilestones.map((child) => (
                        <li key={child.id} className="flex items-center gap-2.5 px-4 py-2.5">
                            <Link
                                href={route('milestones.show', child.id)}
                                className="min-w-0 flex-1 truncate text-sm font-medium hover:text-primary"
                            >
                                {child.title}
                            </Link>
                            <MilestoneStateBadge state={milestoneState(child)} />
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-muted-foreground" data-test="milestone-no-children">
                    {t('milestones.noChildren')}
                </p>
            )}
        </section>
    );
}
