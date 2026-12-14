import { PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import type { MilestoneHealthData } from '@/types';
import type { LateIssue } from '../health-types';

type LateIssuesCardProps = {
    projectId: string;
    lateIssues: LateIssue[];
    milestoneHealth: MilestoneHealthData | null;
};

/** Issues past their due date, plus the late-milestones panel under the
 *  table when the milestone health payload flags any. */
export function LateIssuesCard({ projectId, lateIssues, milestoneHealth }: LateIssuesCardProps) {
    const { t } = useTranslation();
    const lateMilestones = (milestoneHealth?.milestones ?? []).filter((row) => row.inLatePanel);

    return (
        <div className="overflow-hidden rounded-xl border bg-card">
            <div className="flex items-center gap-2.5 border-b px-5 py-3.5">
                <h3 className="text-sm font-semibold">{t('projectHealth.lateIssues')}</h3>
                <div className="flex-1" />
                <Link
                    href={route('issues.index', { project: projectId })}
                    className="text-sm text-muted-foreground hover:text-foreground"
                >
                    {t('projectHealth.allIssues')}
                </Link>
            </div>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('columns.title')}</TableHead>
                        <TableHead>{t('columns.status')}</TableHead>
                        <TableHead>{t('columns.priority')}</TableHead>
                        <TableHead>{t('columns.dueDate')}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {lateIssues.map((issue) => (
                        <TableRow key={issue.id}>
                            <TableCell>
                                <Link
                                    href={route('issues.show', issue.id)}
                                    className="font-medium hover:text-primary"
                                >
                                    {issue.title}
                                </Link>
                            </TableCell>
                            <TableCell>
                                <StatusBadge name={issue.statusName} category={issue.statusCategory} />
                            </TableCell>
                            <TableCell>
                                <PriorityBadge priority={issue.priority} />
                            </TableCell>
                            <TableCell className="font-mono text-xs font-medium text-destructive tabular-nums">
                                {formatDate(issue.dueDate)}
                            </TableCell>
                        </TableRow>
                    ))}
                    {lateIssues.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={4} className="py-6 text-center text-muted-foreground">
                                {t('projectHealth.noLateIssues')}
                            </TableCell>
                        </TableRow>
                    ) : null}
                </TableBody>
            </Table>
            {lateMilestones.length > 0 ? (
                <div data-test="late-milestones" className="border-t px-5 py-3.5">
                    <h4 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                        {t('projectHealth.milestones.latePanel')}
                    </h4>
                    <ul className="mt-2 grid gap-1.5">
                        {lateMilestones.map((row) => (
                            <li key={row.id} data-test="late-milestone-row" data-milestone-id={row.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                <Link
                                    href={route('milestones.show', row.id)}
                                    className="font-medium hover:text-primary"
                                >
                                    {row.title}
                                </Link>
                                <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                    {formatDate(row.targetDate)}
                                </span>
                                <span className="ml-auto font-mono text-xs tabular-nums">
                                    {row.realPercentage !== null ? `${row.realPercentage}%` : '—'}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </div>
    );
}