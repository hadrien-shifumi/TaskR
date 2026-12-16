import { Table, TableBody, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { IssueCard } from '@/components/issue-card';
import { IssueTableRow } from '@/components/issue-row';
import { useTranslation } from 'react-i18next';
import { IndexEmptyState } from './index-empty-state';
import { SortableHead } from './sortable-head';
import type { SortKey } from './sortable-head';
import type { IssueRow } from '@/types';

type IndexListViewProps = {
    /** The page of issues shown, already sorted and filtered server-side. */
    issues?: IssueRow[];
    /** Issues currently visible — the empty state triggers at zero. */
    visibleCount: number;
    /** Whether URL filters are active — switches the empty wording. */
    hasActiveFilters: boolean;
    activeSort: SortKey;
    activeDir: 'asc' | 'desc';
    /** Sorts by a column and returns to page 1. */
    sortBy: (sort: SortKey, dir: 'asc' | 'desc') => void;
};

/** List view: mobile cards plus the desktop table, or the shared
 *  empty state when nothing is visible. */
export function IndexListView({
    issues,
    visibleCount,
    hasActiveFilters,
    activeSort,
    activeDir,
    sortBy,
}: IndexListViewProps) {
    const { t } = useTranslation();

    if (visibleCount === 0) {
        return (
            <IndexEmptyState
                hasActiveFilters={hasActiveFilters}
                className="rounded-xl border bg-card px-5 py-10 text-center"
            />
        );
    }

    return (
        <>
            {/* Mobile: adaptive cards, one per issue. */}
            <div data-test="issues-card-list" className="grid gap-2.5 md:hidden">
                {(issues ?? []).map((issue) => (
                    <IssueCard key={issue.id} issue={issue} />
                ))}
            </div>
            {/* Desktop: the table, unchanged. */}
            <div className="hidden overflow-hidden rounded-xl border bg-card md:block">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <SortableHead
                                sortKey="project"
                                label={t('columns.title')}
                                activeSort={activeSort}
                                activeDir={activeDir}
                                onSort={sortBy}
                                className="w-[30%]"
                            />
                            <SortableHead
                                sortKey="status"
                                label={t('columns.status')}
                                activeSort={activeSort}
                                activeDir={activeDir}
                                onSort={sortBy}
                            />
                            <SortableHead
                                sortKey="priority"
                                label={t('columns.priority')}
                                activeSort={activeSort}
                                activeDir={activeDir}
                                onSort={sortBy}
                            />
                            <TableHead className="hidden md:table-cell">{t('columns.labels')}</TableHead>
                            <TableHead>{t('columns.assignees')}</TableHead>
                            <SortableHead
                                sortKey="due_date"
                                label={t('columns.dueDate')}
                                activeSort={activeSort}
                                activeDir={activeDir}
                                onSort={sortBy}
                            />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {(issues ?? []).map((issue) => (
                            <IssueTableRow key={issue.id} issue={issue} />
                        ))}
                    </TableBody>
                </Table>
            </div>
        </>
    );
}
