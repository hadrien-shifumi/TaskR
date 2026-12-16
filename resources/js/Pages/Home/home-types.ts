/** Health indicators of a project card on the home page — the narrowed
 *  payload the home responder sends (a subset of `@/types` HealthData). */
export interface HealthData {
    issuesByCategory: { backlog: number; in_progress: number; done: number; cancelled: number };
    totalIssues: number;
    completionPercentage: number | null;
    overdueIssues: number;
    expectedPercentage: number | null;
    status: string | null;
    targetDate: string | null;
}

/** One active-project card of the "Projects health" section. */
export interface ProjectCard {
    id: string;
    name: string;
    health: HealthData;
}

/** One assigned-issue row of the "My issues" panel. */
export interface MyIssue {
    id: string;
    title: string;
    projectName: string;
    statusName: string;
    statusCategory: string;
    priority: string;
    dueDate: string | null;
    overdue: boolean;
}

/** Headline counters behind the four stat cards. */
export interface StatsData {
    totalIssues: number;
    openIssues: number;
    overdueIssues: number;
    loggedHoursThisWeek: number;
    activeProjects: number;
    archivedProjects: number;
}

/** Inertia props of the home page. */
export type PageProps = {
    appName: string;
    stats: StatsData;
    projects: ProjectCard[];
    myIssues: MyIssue[];
};
