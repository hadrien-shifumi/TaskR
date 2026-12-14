import { IssueCard } from '@/components/issue-card';
import type { IssueRow } from '@/types';

type IssuesCardListProps = {
    issues: IssueRow[];
};

/** Mobile: adaptive cards, one per issue. */
export function IssuesCardList({ issues }: IssuesCardListProps) {
    return (
        <div data-test="issues-card-list" className="grid gap-2.5 md:hidden">
            {issues.map((issue) => (
                <IssueCard key={issue.id} issue={issue} />
            ))}
        </div>
    );
}
