export interface AuthUser {
    id: number;
    name: string;
    email: string;
    locale: string;
    /** Instance administrator: the account level above the workspaces. */
    isInstanceAdmin: boolean;
}

export interface WorkspaceSummary {
    id: string;
    name: string;
    role: 'owner' | 'member';
}

export interface PageSharedProps {
    [key: string]: unknown;
    auth: {
        user: AuthUser | null;
        /**
         * Whether the public sign-up is offered on a guest page. Always on
         * a public instance; on a private one, only while the instance has
         * no account (the first one becomes its administrator).
         */
        canRegister: boolean;
        /**
         * Whether the signed-in account may create a workspace. Always on
         * a public instance; on a private one, instance administrators
         * only — the server refuses every other account, web and agents.
         */
        canCreateWorkspace: boolean;
    };
    workspace: WorkspaceSummary | null;
    workspaces: WorkspaceSummary[];
    /** Active application locale for the request (en | fr). */
    locale: string;
    /** Unread @mentions of the account in the current workspace. */
    unreadMentions: number;
    /**
     * Instance feature flags (config/taskr.php): what this deployment
     * chose to expose. A falsy flag removes the whole section from the
     * UI — its direct URLs answer 404 server-side, never a dead link.
     */
    features: { chat: boolean };
    /**
     * The current user's running timers in this workspace, oldest first —
     * several may run in parallel, one per issue. Lazy shared prop:
     * rehydrated on every navigation, so closing the browser never stops
     * them — the server timestamp is the truth.
     */
    timers?: TimerState[];
    /**
     * Members and projects mentionable in comments, within the account's
     * perimeter. Deferred prop: absent until the client's parallel partial
     * reload lands.
     */
    mentionables?: Mentionable[];
    /**
     * Active projects of the workspace within the account's perimeter,
     * feeding the sidebar sub-list under the "Projects" nav entry.
     * Lazy shared prop: rehydrated on every navigation.
     */
    navProjects: NavProject[];
    /**
     * Active projects the account manages (project owner/manager, or
     * workspace owner), feeding the sub-menu under the "My time" nav
     * entry. Lazy shared prop: rehydrated on every navigation. Empty for
     * a plain member or a guest: the sub-menu never renders without it.
     */
    navManagedProjects?: NavProject[];
}

/** Minimal project reference for the sidebar sub-list. */
export interface NavProject {
    id: string;
    name: string;
}

/** Live state of one of the user's running timers (shared prop + timer endpoints). */
export interface TimerState {
    id: string;
    issueId: string;
    issueTitle: string;
    /** ISO-8601 start timestamp — the server's clock is the truth. */
    startedAt: string;
    elapsedHours: number;
    exceeds24h: boolean;
}

/**
 * The pre-filled standard-entry proposal produced when a running timer is
 * stopped or replaced: confirming it goes through the ordinary time-entry
 * flow (hours pre-filled, today's date, empty editable note). Stopping
 * several timers at once queues one proposal per timer.
 */
export interface StoppedTimerProposal {
    issueId: string;
    issueTitle: string;
    startedAt: string;
    stoppedAt: string;
    elapsedHours: number;
    roundedHours: number;
    exceeds24h: boolean;
}

/** Autocomplete entry for the comment @mention picker. */
export interface Mentionable {
    handle: string;
    name: string;
    type: 'user' | 'project';
}

/** Minimal user reference embedded in issue payloads. */
export interface UserRef {
    id: string;
    name: string;
}

/** Minimal label reference embedded in issue payloads. */
export interface LabelRef {
    id: string;
    name: string;
    color: string;
}

/** Option row of a milestone select (issue dialogs). */
export interface MilestoneOption {
    id: string;
    title: string;
}

/**
 * Teaser of the milestone attached to an issue, shown on the issue
 * fiche: the dates and the late flag render without a round trip.
 */
export interface MilestoneSummary {
    id: string;
    title: string;
    startDate: string | null;
    targetDate: string | null;
    completedAt: string | null;
    overdue: boolean;
}

/**
 * Milestone row of a project's Échéances tab and detail page: the
 * summary fields plus the parent id (the client rebuilds the tree)
 * and the issue progression computed by the server.
 */
export interface MilestoneCard extends MilestoneSummary {
    description: string | null;
    projectId: string;
    parentId: string | null;
    creatorName: string | null;
    totalIssues: number;
    doneIssues: number;
    cancelledIssues: number;
}

/**
 * Active-descendant summary of an issue: the total, the count per status
 * id and the count per milestone id. A screen compares it with the target
 * status — or the target milestone — to decide whether a move must offer
 * to bring the whole sub-tree along.
 */
export interface DescendantsSummary {
    total: number;
    byStatus: Record<string, number>;
    byMilestone: Record<string, number>;
}

/**
 * Row of the paginated issues list, shared by the workspace issues page
 * and its project-scoped siblings.
 */
export interface IssueRow {
    id: string;
    title: string;
    project: { id: string; name: string };
    status: { id: string; name: string; category: string };
    priority: string;
    dueDate: string | null;
    overdue: boolean;
    blocked: boolean;
    unblockable: boolean;
    hasOpenChild: boolean;
    descendants: DescendantsSummary;
    assignees: UserRef[];
    labels: LabelRef[];
    knowledgePagesCount: number;
    knowledgePageTitles: string[];
}

/**
 * Per-milestone projection of a project (always calculated, never
 * stored): the expected pace (linear start → target, clamped) and
 * the real pace (done issues over unarchived attached issues,
 * cancelled ones in the denominator only), plus the cancelled count,
 * a status badge and the late-panel flag. The in-progress and backlog
 * counts feed the stacked progress bar; the effective start (the
 * milestone's own start date, else the project creation date) anchors
 * the mini-Gantt bar.
 */
export interface MilestoneHealthRow {
    id: string;
    title: string;
    startDate: string | null;
    effectiveStartDate: string | null;
    targetDate: string | null;
    completedAt: string | null;
    totalIssues: number;
    doneIssues: number;
    inProgressIssues: number;
    backlogIssues: number;
    cancelledIssues: number;
    realPercentage: number | null;
    expectedPercentage: number | null;
    status: 'upcoming' | 'achieved' | 'missed' | null;
    inLatePanel: boolean;
}

/** Per-milestone projection payload of the Health page (manager view only). */
export interface MilestoneHealthData {
    milestones: MilestoneHealthRow[];
}

/** Computed health indicators of a project (always calculated, never stored). */
export interface HealthData {
    issuesByCategory: { backlog: number; in_progress: number; done: number; cancelled: number };
    totalIssues: number;
    completionPercentage: number | null;
    overdueIssues: number;
    estimatedHours: number;
    loggedHours: number;
    consumptionRatio: number | null;
    expectedPercentage: number | null;
    weightedCompletionPercentage: number | null;
    leafCompletionPercentage: number | null;
    status: string | null;
    targetDate: string | null;
}

/** Project row payload shared by the projects list and the project screens. */
export interface ProjectRow {
    id: string;
    name: string;
    description: string | null;
    targetDate: string | null;
    archivedAt: string | null;
    health: HealthData | null;
}

/** Minimal editable project reference used by shared dialogs and menus. */
export type ProjectRef = Pick<ProjectRow, 'id' | 'name' | 'description' | 'targetDate'>;

/**
 * One row of the weekly timesheet grid: the hours summed per day of the
 * week and over the whole week, for a single ticket.
 */
export interface TimesheetGrid {
    issueId: string;
    issueTitle: string;
    /** Hours per day, keyed by `YYYY-MM-DD`. Only filled days appear. */
    days: Record<string, number>;
    weekTotal: number;
}

/** Raw entry of the week, for the list view (edit / delete author-only). */
export interface TimeEntryRow {
    id: string;
    authorId: number;
    authorName: string | null;
    issueId: string;
    issueTitle: string;
    workedAt: string;
    hours: number;
    note: string | null;
}

/** Payload of the "My time" page: the week's grid, total and raw entries. */
export interface WeekTimesheet {
    /** Monday of the displayed week, `YYYY-MM-DD`. */
    weekStart: string;
    /** Sunday of the displayed week, `YYYY-MM-DD`. */
    weekEnd: string;
    weekTotal: number;
    grid: TimesheetGrid[];
    entries: TimeEntryRow[];
}

/** Row of the live issue search feeding the "add a line" dialog. */
export interface IssueSearchResult {
    id: string;
    title: string;
    projectId: string;
}
