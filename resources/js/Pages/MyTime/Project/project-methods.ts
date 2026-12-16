/** Sentinel of the "everyone" choice of the collaborator filter. */
export const ALL_AUTHORS = 'all';

/** The navigation query of the page: the week always rides along and the
 *  author param is dropped when the whole team is selected, so filtered
 *  URLs stay clean and shareable. */
export function weekQuery(week: string, author: number | null): Record<string, string | number> {
    return {
        week,
        ...(author !== null ? { author: author } : {}),
    };
}
