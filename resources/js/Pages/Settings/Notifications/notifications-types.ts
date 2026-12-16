/** Digest cadence of the notification preferences. */
export type DigestFrequency = 'daily' | 'weekly';

/** The user's notification preferences, as the responder sends them. */
export type NotificationPreferences = {
    enabled: boolean;
    frequency: DigestFrequency;
    upcomingThresholdDays: number;
    timezone: string;
    lastDigestAt?: string | null;
};

/** Inertia props of the notifications settings page. */
export type PageProps = {
    preferences: NotificationPreferences;
    timezones: string[];
};
