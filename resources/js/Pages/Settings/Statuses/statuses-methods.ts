/** Moves the id at `from` onto `to`, shifting the in-between ids for the reorder call. */
export const reorderIds = (ids: string[], from: number, to: number): string[] => {
    const next = [...ids];
    const [moved] = next.splice(from, 1);
    next.splice(to, 0, moved);
    return next;
};
