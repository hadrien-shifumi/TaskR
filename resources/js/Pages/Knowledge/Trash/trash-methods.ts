/**
 * Mirror of PurgeKnowledgeTrash::RETENTION_DAYS (30 days): the purge date
 * shown per row is deletedAt plus this retention. Keep both in sync —
 * the command purges what this column promises.
 */
const TRASH_RETENTION_DAYS = 30;

const DAY_MS = 86_400_000;

/** Days left before the automatic purge, floored at 0. */
export function daysBeforePurge(deletedAt: string | null): number {
    if (!deletedAt) {
        return 0;
    }
    const purgeAt = new Date(deletedAt).getTime() + TRASH_RETENTION_DAYS * DAY_MS;

    return Math.max(0, Math.ceil((purgeAt - Date.now()) / DAY_MS));
}
