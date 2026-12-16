import { PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import type { MyIssue } from '../home-types';

type MyIssuesSectionProps = {
    myIssues: MyIssue[];
};

/** Assigned issues panel — compact list on mobile, full table on desktop. */
export function MyIssuesSection({ myIssues }: MyIssuesSectionProps) {
    const { t } = useTranslation();

    return (
        <section className="mt-6 overflow-hidden rounded-xl border bg-card">
            <div className="flex items-center gap-2.5 border-b px-5 py-3.5">
                <h3 className="text-sm font-semibold">{t('home.myIssues')}</h3>
                <div className="flex-1" />
                <Button variant="ghost" size="sm" render={<Link href={route('issues.index')} />}>
                    {t('home.viewAllIssues')}
                </Button>
            </div>
            {myIssues.length === 0 ? (
                <p className="px-5 py-6 text-center text-muted-foreground">
                    {t('home.noAssignedIssues')}
                </p>
            ) : (
                <>
                    {/* Mobile: a compact list, no table scroll. */}
                    <ul className="divide-y md:hidden" data-test="my-issues-mobile-list">
                        {myIssues.map((issue) => (
                            <li key={issue.id} className="flex items-center gap-2.5 px-4 py-3">
                                <Link
                                    href={route('issues.show', issue.id)}
                                    className="min-w-0 flex-1 truncate text-sm font-medium hover:text-primary"
                                >
                                    {issue.title}
                                </Link>
                                <StatusBadge name={issue.statusName} category={issue.statusCategory} />
                                {issue.dueDate ? (
                                    <span
                                        className={`font-mono text-xs tabular-nums ${
                                            issue.overdue ? 'font-medium text-destructive' : 'text-muted-foreground'
                                        }`}
                                    >
                                        {formatDate(issue.dueDate)}
                                    </span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                    {/* Desktop: the table, unchanged. */}
                    <div className="hidden md:block">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('columns.title')}</TableHead>
                                    <TableHead>{t('columns.project')}</TableHead>
                                    <TableHead>{t('columns.status')}</TableHead>
                                    <TableHead>{t('columns.priority')}</TableHead>
                                    <TableHead>{t('columns.dueDate')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {myIssues.map((issue) => (
                                    <TableRow key={issue.id}>
                                        <TableCell>
                                            <Link href={route('issues.show', issue.id)} className="font-medium hover:text-primary">
                                                {issue.title}
                                            </Link>
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">{issue.projectName}</TableCell>
                                        <TableCell>
                                            <StatusBadge name={issue.statusName} category={issue.statusCategory} />
                                        </TableCell>
                                        <TableCell>
                                            <PriorityBadge priority={issue.priority} />
                                        </TableCell>
                                        <TableCell
                                            className={`font-mono text-xs tabular-nums ${
                                                issue.overdue ? 'font-medium text-destructive' : 'text-muted-foreground'
                                            }`}
                                        >
                                            {issue.dueDate ? formatDate(issue.dueDate) : '—'}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </>
            )}
        </section>
    );
}
