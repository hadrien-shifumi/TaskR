import { PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Link } from '@inertiajs/react';
import { CornerDownRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { issueTree } from '../show-methods';
import type { MilestoneIssue } from '../show-types';

type MilestoneIssuesProps = {
    issues: MilestoneIssue[];
};

/** The attached issues, indented depth-first under their parent issue. */
export function MilestoneIssues({ issues }: MilestoneIssuesProps) {
    const { t } = useTranslation();

    return (
        <section>
            <h2 className="mb-3 text-base font-semibold">{t('milestones.issues')}</h2>
            {issues.length > 0 ? (
                <ul className="overflow-hidden rounded-xl border bg-card divide-y" data-test="milestone-issues">
                    {issueTree(issues).map(({ issue, depth }) => (
                        <li key={issue.id} data-depth={depth}>
                            <Link
                                href={route('issues.show', issue.id)}
                                className="flex flex-wrap items-center gap-2.5 py-2.5 pr-4 text-sm hover:bg-accent/40"
                                style={{ paddingLeft: `${1 + depth * 1.5}rem` }}
                            >
                                {depth > 0 ? (
                                    <CornerDownRight className="size-3.5 shrink-0 text-muted-foreground" aria-hidden />
                                ) : null}
                                <span className="min-w-0 flex-1 truncate font-medium">{issue.title}</span>
                                <PriorityBadge priority={issue.priority} />
                                <StatusBadge name={issue.status.name} category={issue.status.category} />
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-muted-foreground" data-test="milestone-no-issues">
                    {t('milestones.noIssues')}
                </p>
            )}
        </section>
    );
}
