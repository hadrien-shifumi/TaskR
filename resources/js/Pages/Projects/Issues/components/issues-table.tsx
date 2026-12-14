import { IssueTableRow } from '@/components/issue-row';
import { Table, TableBody, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useTranslation } from 'react-i18next';
import type { IssueRow } from '@/types';

type IssuesTableProps = {
    issues: IssueRow[];
};

/** Desktop: the ticket table, same columns as the workspace issues list. */
export function IssuesTable({ issues }: IssuesTableProps) {
    const { t } = useTranslation();

    return (
        <div className="hidden overflow-hidden rounded-xl border bg-card md:block">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead className="w-[30%]">{t('columns.title')}</TableHead>
                        <TableHead>{t('columns.status')}</TableHead>
                        <TableHead>{t('columns.priority')}</TableHead>
                        <TableHead className="hidden md:table-cell">{t('columns.labels')}</TableHead>
                        <TableHead>{t('columns.assignees')}</TableHead>
                        <TableHead>{t('columns.dueDate')}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {issues.map((issue) => (
                        <IssueTableRow key={issue.id} issue={issue} />
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
