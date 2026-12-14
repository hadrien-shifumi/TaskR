import { PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Card, CardContent } from '@/components/ui/card';
import { formatDate } from '@/lib/format-date';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { AssignedIssue } from '../member-activity-types';

type MemberActivityWorkCardProps = {
    assignedIssues: AssignedIssue[];
};

/** What the member is working on right now: the open issues assigned to
 *  them on the project. */
export function MemberActivityWorkCard({ assignedIssues }: MemberActivityWorkCardProps) {
    const { t } = useTranslation();

    return (
        <Card className="py-5" data-test="member-work">
            <CardContent className="grid gap-3.5 px-5">
                <div className="flex items-center justify-between gap-2">
                    <h2 className="text-base font-semibold">{t('projectHealth.memberActivity.currentWork')}</h2>
                    <span className="font-mono text-xs text-muted-foreground tabular-nums">
                        {t('projectHealth.issuesCount', { count: assignedIssues.length })}
                    </span>
                </div>
                {assignedIssues.length === 0 ? (
                    <p className="text-sm text-muted-foreground" data-test="member-work-empty">
                        {t('projectHealth.memberActivity.noWork')}
                    </p>
                ) : (
                    <ul className="divide-y">
                        {assignedIssues.map((issue) => (
                            <li
                                key={issue.id}
                                data-test="member-work-issue"
                                className="flex flex-wrap items-center gap-2.5 py-3"
                            >
                                <StatusBadge name={issue.statusName} category={issue.statusCategory} />
                                <Link href={route('issues.show', issue.id)} className="font-medium hover:text-primary">
                                    {issue.title}
                                </Link>
                                <PriorityBadge priority={issue.priority} />
                                {issue.dueDate ? (
                                    <span
                                        className={`font-mono text-xs font-medium tabular-nums ${
                                            issue.overdue ? 'text-destructive' : 'text-muted-foreground'
                                        }`}
                                    >
                                        {formatDate(issue.dueDate)}
                                    </span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}
