import type { MilestoneCard } from '@/types';

/** One row of the indented milestone tree: the milestone and its depth. */
export interface MilestoneTreeRow {
    milestone: MilestoneCard;
    depth: number;
}

/** Inertia props of the project milestones page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    milestones: MilestoneCard[];
    canContribute: boolean;
    canManage: boolean;
};
