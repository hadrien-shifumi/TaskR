import type { DescendantsSummary, LabelRef, MilestoneOption, MilestoneSummary, TimerState, UserRef } from '@/types';

/** Dependency teaser listed on the fiche (blocker or blocked issue). */
export type DependencyRef = {
    id: string;
    title: string;
    statusName: string | null;
    statusCategory: string | null;
};

/**
 * Row of the "blocks" mirror. Carries the dependent's own blocker ids so
 * a removal from this side can re-sync the dependent minus this issue.
 */
export type BlocksRef = DependencyRef & { blockerIds: string[] };

/**
 * Knowledge page linked to the issue. Trashed pages stay linked and are
 * flagged: the fiche shows them with an "in trash" badge.
 */
export type KnowledgePageRef = {
    id: string;
    title: string;
    projectId: string | null;
    trashed: boolean;
};

export type IssueDetail = {
    id: string;
    title: string;
    description: string | null;
    createdAt: string | null;
    creatorName: string | null;
    project: { id: string; name: string };
    status: { id: string; name: string; category: string };
    priority: string;
    dueDate: string | null;
    overdue: boolean;
    estimatedHours: number | null;
    loggedHours: number;
    remainingHours: number | null;
    isArchived: boolean;
    archivedAt: string | null;
    assignees: UserRef[];
    labels: LabelRef[];
    /** Milestone attached to the issue (at most one). */
    milestone: MilestoneSummary | null;
    parent: { id: string; title: string; statusName: string | null } | null;
    /** Auto-completion option: the parent follows its children into a terminal category. */
    autoCompleteChildren: boolean;
    children: {
        id: string;
        title: string;
        statusId: string | null;
        statusName: string | null;
        statusCategory: string | null;
        assignees: UserRef[];
    }[];
    /** Active sub-tickets per status: the move dialog's decision data. */
    descendants: DescendantsSummary;
    blockedBy: DependencyRef[];
    blocks: BlocksRef[];
    isBlocked: boolean;
    isUnblockable: boolean;
    knowledgePages: KnowledgePageRef[];
};

export type TimeEntry = {
    id: string;
    authorId: number;
    authorName: string;
    workedAt: string | null;
    hours: number;
    note: string | null;
};

export type CommentItem = {
    id: string;
    body: string;
    authorId: number;
    authorName: string;
    createdAt: string | null;
};

/** Single before → after change of an activity event (null = emptied value). */
export type ActivityChange = {
    before: unknown;
    after: unknown;
};

/**
 * Audit timeline row: journalled event with a dotted type ('issue.created'),
 * a null actor for system events and the changed fields. Descending order
 * is chosen by the backend query. `commentId` links comment events to the
 * comment they are about; `changes` may also carry flat added/removed lists
 * (assignees, knowledge pages), hence the `unknown` value type.
 */
export type ActivityEvent = {
    id: string;
    type: string;
    actor: { id: number; name: string } | null;
    createdAt: string | null;
    commentId: string | null;
    changes: Record<string, ActivityChange | unknown>;
};

/** Inertia props of the issue fiche page. */
export type PageProps = {
    issue: IssueDetail;
    /**
     * Deferred props: absent from the first paint, delivered by the
     * client's parallel partial reload. The shell renders with empty
     * threads until they land.
     */
    comments?: CommentItem[];
    timeEntries: TimeEntry[];
    activity?: ActivityEvent[];
    statuses: { id: string; name: string; category: string }[];
    members: UserRef[];
    labels: LabelRef[];
    dependencyCandidates?: { id: string; title: string }[];
    milestoneOptions: MilestoneOption[];
    canContribute: boolean;
    projects: { id: string; name: string }[];
    /** Shared prop — the user's running timers in this workspace. */
    timers?: TimerState[];
    /** Shared by HandleInertiaRequests — drives the owner-only archive button. */
    workspace?: { role?: string } | null;
};
