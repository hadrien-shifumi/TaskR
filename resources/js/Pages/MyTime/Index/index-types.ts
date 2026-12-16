import type { WeekTimesheet } from '@/types';

/** Inertia props of the "My time" index page, as the responder renders it. */
export type PageProps = WeekTimesheet & {
    /** Set when the requested URL week was clamped onto the current one. */
    warning?: string | null;
} & Record<string, unknown>;

/** Payload of the weekly store request: the lines being added ride it. */
export type StorePayload = {
    week: string;
    lines: {
        issueId: string;
        note: string | null;
        days: Record<string, number>;
    }[];
};
