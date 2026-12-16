import type { LabelRef, MilestoneOption, TimerState, UserRef } from '@/types';
import type { DescendantsSummary, HealthData } from '@/types';
import type { TemplateOption } from '@/Pages/Issues/Index/index-types';
import type { IssueDetailPayload } from './components/board-issue-detail-dialog';

/** One issue card of a board column. */
export interface BoardIssue {
    id: string;
    title: string;
    priority: string;
    dueDate: string | null;
    overdue: boolean;
    blocked: boolean;
    unblockable: boolean;
    hasOpenChild: boolean;
    descendants: DescendantsSummary;
    assignees: { id: number; name: string }[];
    knowledgePagesCount: number;
    knowledgePageTitles: string[];
    parent: { id: string; title: string } | null;
    root: { id: string; title: string } | null;
    childrenProgress: { done: number; total: number };
}

/** One status column of the board. */
export interface BoardColumn {
    id: string;
    name: string;
    category: string;
    issuesCount: number;
    issues: BoardIssue[];
}

/** A member of the project, offered by the assignee filter. */
export interface ProjectPerson {
    id: number;
    name: string;
}

/** Inertia props of the project board page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    health: HealthData;
    columns: BoardColumn[];
    filters: Record<string, string>;
    /** Project total before any filter — the "visible / total" counter. */
    totalUnfiltered: number;
    projectPeople: ProjectPerson[];
    currentUserId: number | null;
    /**
     * Creation-dialog data, fed by the board payload. Optional for now: the
     * matching dialog sections stay hidden until the payload ships them.
     */
    labels?: LabelRef[];
    templates?: TemplateOption[];
    members?: UserRef[];
    /** Milestones of the project, offered by the creation dialog. */
    milestones?: MilestoneOption[];
    /** Present when the URL carries an `?issue=` param: the modal is open. */
    issueDetail?: IssueDetailPayload | null;
    /** May the user write this project's content? False for a roster Guest. */
    canContribute?: boolean;
    /** Shared prop — the user's running timers in this workspace. */
    timers?: TimerState[];
    /** Shared by HandleInertiaRequests — drives the owner-only archive button. */
    workspace?: { role?: string } | null;
};