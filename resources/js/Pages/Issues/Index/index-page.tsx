import { CreateIssueDialog } from '@/components/create-issue-dialog';
import { FlashBanner } from '@/components/flash-banner';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { downloadExport } from '@/lib/download-export';
import type { IssueRow, LabelRef, MilestoneOption, UserRef } from '@/types';
import { CreateLabelDialog } from './components/create-label-dialog';
import { IndexFilterBar } from './components/index-filter-bar';
import { IndexKanbanView } from './components/index-kanban-view';
import { IndexListView } from './components/index-list-view';
import { IndexPagination } from './components/index-pagination';
import { IssuesViewSwitcher } from './components/issues-view-switcher';
import type { SortKey } from './components/sortable-head';
import { KANBAN_ONLY_PROPS, LIST_ONLY_PROPS, resolvePagination, resolveSort, visibleIssuesCount } from './index-methods';
import type { ProjectBoard, SavedViewOption, TemplateOption } from './index-types';

type PageProps = {
    issues?: IssueRow[];
    total?: number;
    totalUnfiltered: number;
    view: 'list' | 'kanban';
    /** Current list page (list view only, 1-based). */
    page?: number;
    /** Tickets per page (list view only). */
    perPage?: number;
    projectBoards?: ProjectBoard[];
    /** Active URL filters; `label` is an array when several labels are selected. */
    filters: Record<string, string | string[]>;
    projects: { id: string; name: string }[];
    /** May the user create an issue anywhere? False when every team line carries the Guest role. */
    canCreateIssue: boolean;
    /** Jalon filter options: only the milestones of the accessible projects. */
    milestones: MilestoneOption[];
    statuses: { id: string; name: string; category: string }[];
    labels: LabelRef[];
    members: UserRef[];
    templates: TemplateOption[];
    savedViews: SavedViewOption[];
};

/** /issues: the filtered list or the per-project kanban, one URL-driven
 *  filter state shared by both views, plus the pagebar (export, view
 *  switcher, new label / new issue) and the create dialogs. */
export default function Index() {
    const {
        issues,
        total,
        totalUnfiltered,
        view,
        page,
        perPage,
        projectBoards,
        filters,
        projects,
        milestones,
        statuses,
        labels,
        members,
        templates,
        savedViews,
        canCreateIssue,
    } = usePage<PageProps>().props;
    const { t } = useTranslation();
    const [creating, setCreating] = useState(false);
    const [creatingLabel, setCreatingLabel] = useState(false);
    const [exportError, setExportError] = useState<string | null>(null);

    /** Sets one URL filter; an empty value removes the param so filtered
     *  URLs stay clean and shareable. Array values serialize as `key[]`. */
    const setFilter = (key: string, value: string | string[]) => {
        const next: Record<string, string | string[]> = { ...filters };
        if (value === '' || (Array.isArray(value) && value.length === 0)) {
            delete next[key];
        } else {
            next[key] = value;
        }
        router.get(route('issues.index'), next, {
            preserveState: true,
            only: view === 'kanban' ? KANBAN_ONLY_PROPS : LIST_ONLY_PROPS,
        });
    };

    /** Sorts by a column and returns to page 1. Clicking the default
     *  created order again clears the params so the URL stays clean. */
    const sortBy = (sort: SortKey, dir: 'asc' | 'desc') => {
        const next: Record<string, string | string[]> = { ...filters };
        delete next.page;
        if (sort === 'created' && dir === 'desc') {
            delete next.sort;
            delete next.dir;
        } else {
            next.sort = sort;
            next.dir = dir;
        }
        router.get(route('issues.index'), next, {
            preserveState: true,
            only: LIST_ONLY_PROPS,
        });
    };

    /** Navigates to a list page, keeping every active filter and the sort. */
    const goToPage = (target: number) => {
        const next: Record<string, string | string[]> = { ...filters };
        if (target <= 1) {
            delete next.page;
        } else {
            next.page = String(target);
        }
        router.get(route('issues.index'), next, {
            preserveState: true,
            only: LIST_ONLY_PROPS,
        });
    };

    /** Downloads the current filtered selection as CSV or JSON. The page
     *  filters travel untouched — what is on screen is what gets exported —
     *  while the view and pagination params stay behind. A refusal (beyond
     *  the row limit) shows the server's localized message. */
    const exportIssues = async (format: 'csv' | 'json') => {
        setExportError(null);

        const { view: _view, page: _page, ...exportFilters } = filters;
        const result = await downloadExport(
            route('issues.export'),
            { ...exportFilters, format },
            t('issuesPage.export.failed'),
        );

        if (!result.ok) {
            setExportError(result.error);
        }
    };

    const { sort: activeSort, dir: activeDir } = resolveSort(filters);
    const hasActiveFilters = Object.keys(filters).length > 0;
    const visibleCount = visibleIssuesCount(view, projectBoards, issues);
    const { currentPage, filteredTotal, lastPage } = resolvePagination(page, perPage, total, visibleCount);

    return (
        <AppLayout
            title={t('issuesPage.title')}
            subtitle={t('issuesPage.subtitle')}
            actions={
                <>
                    <DropdownMenu>
                        <DropdownMenuTrigger
                            render={
                                <Button
                                    variant="outline"
                                    size="sm"
                                    data-test="issues-export"
                                    aria-label={t('issuesPage.export.aria')}
                                />
                            }
                        >
                            <Download aria-hidden />
                            {t('issuesPage.export.button', { count: filteredTotal })}
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuGroup>
                                <DropdownMenuLabel>
                                    {t('issuesPage.export.label')}
                                </DropdownMenuLabel>
                                <DropdownMenuItem data-test="issues-export-csv" onClick={() => exportIssues('csv')}>
                                    {t('issuesPage.export.csv')}
                                </DropdownMenuItem>
                                <DropdownMenuItem data-test="issues-export-json" onClick={() => exportIssues('json')}>
                                    {t('issuesPage.export.json')}
                                </DropdownMenuItem>
                            </DropdownMenuGroup>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <IssuesViewSwitcher active={view} filters={filters} />
                    <Button variant="outline" size="sm" onClick={() => setCreatingLabel(true)}>
                        {t('issuesPage.newLabel')}
                    </Button>
                    {canCreateIssue ? (
                        <Button size="sm" onClick={() => setCreating(true)}>
                            {t('issues.newIssue')}
                        </Button>
                    ) : null}
                </>
            }
        >
            <Head title={t('issuesPage.title')} />

            <FlashBanner />

            {exportError ? (
                <p role="alert" data-test="export-error" className="mb-3.5 text-sm text-destructive">
                    {exportError}
                </p>
            ) : null}

            <IndexFilterBar
                filters={filters}
                setFilter={setFilter}
                savedViews={savedViews}
                members={members}
                projects={projects}
                milestones={milestones}
                statuses={statuses}
                labels={labels}
                visible={visibleCount}
                totalUnfiltered={totalUnfiltered}
            />

            {view === 'kanban' ? (
                <IndexKanbanView projectBoards={projectBoards} hasActiveFilters={hasActiveFilters} />
            ) : (
                <>
                    <IndexListView
                        issues={issues}
                        visibleCount={visibleCount}
                        hasActiveFilters={hasActiveFilters}
                        activeSort={activeSort}
                        activeDir={activeDir}
                        sortBy={sortBy}
                    />
                    <IndexPagination
                        currentPage={currentPage}
                        lastPage={lastPage}
                        filteredTotal={filteredTotal}
                        goToPage={goToPage}
                    />
                </>
            )}

            <p className="mt-3 text-[13px] text-muted-foreground">
                {t('issuesPage.ulidNote')}
            </p>

            <CreateIssueDialog
                open={creating}
                onClose={() => setCreating(false)}
                projects={projects}
                statuses={statuses}
                labels={labels}
                templates={templates}
            />

            <CreateLabelDialog open={creatingLabel} onClose={() => setCreatingLabel(false)} />
        </AppLayout>
    );
}
