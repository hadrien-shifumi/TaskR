import type { WeekTimesheet } from '@/types';

/** Inertia props of the "Project" page of the "My time" family. */
export type PageProps = WeekTimesheet & {
    /** The project being read, fixed by the URL. */
    project: {
        id: string;
        name: string;
    };
    /** The filter's source: the roster plus this week's authors, by name. */
    members: {
        id: number;
        name: string;
    }[];
    /** The active collaborator filter; null = the whole team. */
    authorId: number | null;
    /** Set when the requested URL week was clamped onto the current one. */
    warning?: string | null;
} & Record<string, unknown>;
