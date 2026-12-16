import type { MilestoneIssue } from './show-types';

/** Flatten the milestone issues into a depth-first tree: a child is listed
 *  right under its parent; an issue whose parent sits outside the
 *  milestone is a root.
 */
export function issueTree(issues: MilestoneIssue[]): { issue: MilestoneIssue; depth: number }[] {
    const ids = new Set(issues.map((issue) => issue.id));
    const byParent = new Map<string | null, MilestoneIssue[]>();

    for (const issue of issues) {
        const key = issue.parentId !== null && ids.has(issue.parentId) ? issue.parentId : null;
        byParent.set(key, [...(byParent.get(key) ?? []), issue]);
    }

    const rows: { issue: MilestoneIssue; depth: number }[] = [];
    const walk = (parentId: string | null, depth: number) => {
        for (const issue of byParent.get(parentId) ?? []) {
            rows.push({ issue, depth });
            walk(issue.id, depth + 1);
        }
    };
    walk(null, 0);

    return rows;
}
