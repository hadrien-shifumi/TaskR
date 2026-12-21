/** One day of the trend series, zero-filled by the backend. */
export interface TrendPoint {
    date: string;
    opened: number;
    closed: number;
    moved: number;
}

/** Backend payload of the trend charts (Projects/Health). */
export interface TrendsData {
    period: '30' | '90' | 'all';
    points: TrendPoint[];
    /** Day of the first journalled status change; closures and moves only exist from then on. */
    journalSince: string | null;
}

/** Current ticket counts per status category (the Health payload). */
export interface IssuesByCategory {
    backlog: number;
    in_progress: number;
    done: number;
    cancelled: number;
}

export type Period = TrendsData['period'];

/** Props of the charts card: every view receives them and plots what it needs. */
export type ProjectTrendsProps = {
    projectId: string;
    trends: TrendsData;
    /** Current per-category counts: feeds the issues-by-type pie. */
    categories: IssuesByCategory;
};
