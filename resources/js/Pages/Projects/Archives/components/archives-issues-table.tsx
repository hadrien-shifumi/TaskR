import { AvatarStack, PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Link, router } from '@inertiajs/react';
import { ArchiveRestore } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { formatShortDate } from '@/lib/format-date';
import type { ArchivedIssue } from '../archives-types';

type ArchivesIssuesTableProps = {
    issues: ArchivedIssue[];
    /** Unarchiving is reserved to the workspace owner: the toggle cascades
     *  back to the issue subtree. */
    canUnarchive: boolean;
};

/** Read-only history of the archived issues, most recent first. */
export function ArchivesIssuesTable({ issues, canUnarchive }: ArchivesIssuesTableProps) {
    const { t } = useTranslation();

    const unarchive = (issueId: string) => {
        router.post(route('issues.archive', issueId));
    };

    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>{t('projectArchives.issue')}</TableHead>
                    <TableHead>{t('projectArchives.status')}</TableHead>
                    <TableHead>{t('projectArchives.priority')}</TableHead>
                    <TableHead>{t('projectArchives.assignees')}</TableHead>
                    <TableHead>{t('projectArchives.archivedAt')}</TableHead>
                    {canUnarchive ? <TableHead className="w-0" /> : null}
                </TableRow>
            </TableHeader>
            <TableBody>
                {issues.map((issue) => (
                    <TableRow key={issue.id}>
                        <TableCell>
                            <Link
                                href={route('issues.show', issue.id)}
                                className="font-medium hover:underline"
                            >
                                {issue.title}
                            </Link>
                        </TableCell>
                        <TableCell>
                            <StatusBadge name={issue.status.name} category={issue.status.category} />
                        </TableCell>
                        <TableCell>
                            <PriorityBadge priority={issue.priority} />
                        </TableCell>
                        <TableCell>
                            <AvatarStack people={issue.assignees} />
                        </TableCell>
                        <TableCell className="tabular-nums">
                            {formatShortDate(issue.archivedAt)}
                        </TableCell>
                        {canUnarchive ? (
                            <TableCell>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    data-test={`archive-restore-${issue.id}`}
                                    onClick={() => unarchive(issue.id)}
                                >
                                    <ArchiveRestore className="size-3.5" aria-hidden />
                                    {t('projectArchives.unarchive')}
                                </Button>
                            </TableCell>
                        ) : null}
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}