import type { HealthData, MilestoneHealthData } from '@/types';
import type { TrendsData } from '@/components/project-trends';

/** An issue past its due date, listed in the late-issues panel. */
export interface LateIssue {
    id: string;
    title: string;
    priority: string;
    dueDate: string | null;
    statusName: string;
    statusCategory: string;
}

/** One member's workload row of the team workload table. */
export interface PersonWorkload {
    userId: number;
    userName: string;
    openIssues: number;
    totalIssues: number;
    overdueIssues: number;
    estimatedHours: number;
    loggedHours: number;
}

/** Inertia props of the project health page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    health: HealthData | null;
    canSeeGlobalKpis: boolean;
    trends: TrendsData | null;
    milestoneHealth: MilestoneHealthData | null;
    myWorkload: PersonWorkload | null;
    teamWorkload: PersonWorkload[] | null;
    lateIssues: LateIssue[];
};