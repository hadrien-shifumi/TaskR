import type { IssueRow, MilestoneCard } from '@/types';

/** One issue attached to the milestone, carrying its parent link. */
export type MilestoneIssue = IssueRow & { parentId: string | null };

/** The milestone fiche: the card fields plus its parent, children and issues. */
export type MilestoneDetail = MilestoneCard & {
    parent: { id: string; title: string } | null;
    children: MilestoneCard[];
    issues: MilestoneIssue[];
};

/** Inertia props of the milestone detail page. */
export type PageProps = {
    milestone: MilestoneDetail;
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    canContribute: boolean;
    canManage: boolean;
};
