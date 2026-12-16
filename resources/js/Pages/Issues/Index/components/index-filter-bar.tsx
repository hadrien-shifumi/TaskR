import { FilterBar } from '@/components/filter-bar';
import { FilterMultiSelect } from '@/components/filter-multi-select';
import { FilterSelect } from '@/components/filter-select';
import { Input } from '@/components/ui/input';
import { SavedViewsPicker } from './saved-views-picker';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { CATEGORY_OPTIONS, PRIORITY_OPTIONS, readFilter, readMultiFilter } from '../index-methods';
import type { LabelRef, MilestoneOption, UserRef } from '@/types';
import type { SavedViewOption } from '../index-types';

type IndexFilterBarProps = {
    /** Active URL filters, shared by the list and kanban views. */
    filters: Record<string, string | string[]>;
    /** Sets one URL filter — shared by every control of the bar. */
    setFilter: (key: string, value: string | string[]) => void;
    savedViews: SavedViewOption[];
    members: UserRef[];
    projects: { id: string; name: string }[];
    milestones: MilestoneOption[];
    statuses: { id: string; name: string; category: string }[];
    labels: LabelRef[];
    /** Issues currently visible, shown next to the total. */
    visible: number;
    /** Issues ignoring every filter. */
    totalUnfiltered: number;
};

/** The filter bar: debounced title search, saved views and every
 *  URL-driven filter select. Each change rewrites the /issues URL. */
export function IndexFilterBar({
    filters,
    setFilter,
    savedViews,
    members,
    projects,
    milestones,
    statuses,
    labels,
    visible,
    totalUnfiltered,
}: IndexFilterBarProps) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(readFilter(filters, 'q'));

    // Debounced title search: the query param follows the input with a beat.
    useEffect(() => {
        const timer = setTimeout(() => {
            if (search !== readFilter(filters, 'q')) {
                setFilter('q', search);
            }
        }, 300);
        return () => clearTimeout(timer);
    }, [search]);

    const categoryOptions = CATEGORY_OPTIONS.map((category) => ({
        value: category,
        label: t(`statusCategory.${category}`),
    }));

    const priorityOptions = PRIORITY_OPTIONS.map((priority) => ({
        value: priority,
        label: t(`priority.${priority}`),
    }));

    const assigneeOptions = members.map((member) => ({
        // User ids are integers, but the URL filter is a string — normalize
        // so the select's label lookup and Base UI's value matching agree.
        value: String(member.id),
        label: member.name,
    }));

    const projectOptions = projects.map((project) => ({
        value: project.id,
        label: project.name,
    }));

    const milestoneOptions = milestones.map((milestone) => ({
        value: milestone.id,
        label: milestone.title,
    }));

    const statusOptions = statuses.map((status) => ({
        value: status.id,
        label: status.name,
    }));

    const labelOptions = labels.map((label) => ({
        value: label.id,
        label: label.name,
    }));

    const overdueOptions = [{ value: '1', label: t('issuesPage.filters.overdue') }];

    const blockedOptions = [{ value: '1', label: t('issuesPage.filters.blocked') }];

    return (
        <FilterBar
            search={search}
            onSearchChange={setSearch}
            searchPlaceholder={t('issuesPage.searchPlaceholder')}
            searchAriaLabel={t('issuesPage.searchAria')}
            searchClassName="w-full sm:w-50"
            visible={visible}
            total={totalUnfiltered}
        >
            <SavedViewsPicker views={savedViews} filters={filters} />
            <FilterSelect
                testId="filter-select-category"
                value={readFilter(filters, 'category')}
                options={categoryOptions}
                allLabel={t('issuesPage.filters.allStatuses')}
                ariaLabel={t('issuesPage.filters.category')}
                onChange={(value) => setFilter('category', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-status"
                value={readFilter(filters, 'status')}
                options={statusOptions}
                allLabel={t('issuesPage.filters.status')}
                ariaLabel={t('issuesPage.filters.status')}
                onChange={(value) => setFilter('status', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <FilterMultiSelect
                testId="filter-labels"
                values={readMultiFilter(filters, 'label')}
                options={labelOptions}
                allLabel={t('issuesPage.filters.allLabels')}
                ariaLabel={t('issuesPage.filters.labels')}
                onChange={(values) => setFilter('label', values)}
                className="h-7.5 w-36 text-[13px]"
            />
            <label className="flex items-center gap-1.5 text-[13px] text-muted-foreground">
                <span>{t('issuesPage.filters.dueAfter')}</span>
                <Input
                    type="date"
                    value={readFilter(filters, 'due_after')}
                    onChange={(e) => setFilter('due_after', e.target.value)}
                    aria-label={t('issuesPage.filters.dueAfter')}
                    data-test="filter-due-after"
                    className="h-7.5 w-36 text-[13px]"
                />
            </label>
            <label className="flex items-center gap-1.5 text-[13px] text-muted-foreground">
                <span>{t('issuesPage.filters.dueBefore')}</span>
                <Input
                    type="date"
                    value={readFilter(filters, 'due_before')}
                    onChange={(e) => setFilter('due_before', e.target.value)}
                    aria-label={t('issuesPage.filters.dueBefore')}
                    data-test="filter-due-before"
                    className="h-7.5 w-36 text-[13px]"
                />
            </label>
            <FilterSelect
                testId="filter-select-priority"
                value={readFilter(filters, 'priority')}
                options={priorityOptions}
                allLabel={t('issuesPage.filters.allPriorities')}
                ariaLabel={t('issuesPage.filters.priority')}
                onChange={(value) => setFilter('priority', value)}
                className="h-7.5 w-32 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-assignee"
                value={readFilter(filters, 'assignee')}
                options={assigneeOptions}
                allLabel={t('issuesPage.filters.allAssignees')}
                ariaLabel={t('issuesPage.filters.assignee')}
                onChange={(value) => setFilter('assignee', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-project"
                value={readFilter(filters, 'project')}
                options={projectOptions}
                allLabel={t('issuesPage.filters.allProjects')}
                ariaLabel={t('issuesPage.filters.project')}
                onChange={(value) => setFilter('project', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-milestone"
                value={readFilter(filters, 'milestone')}
                options={milestoneOptions}
                allLabel={t('issuesPage.filters.allMilestones')}
                ariaLabel={t('issuesPage.filters.milestone')}
                onChange={(value) => setFilter('milestone', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-overdue"
                value={readFilter(filters, 'overdue')}
                options={overdueOptions}
                allLabel={t('issuesPage.filters.allIssues')}
                ariaLabel={t('issuesPage.filters.overdue')}
                onChange={(value) => setFilter('overdue', value)}
                className="h-7.5 w-32 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-blocked"
                value={readFilter(filters, 'blocked')}
                options={blockedOptions}
                allLabel={t('issuesPage.filters.allIssues')}
                ariaLabel={t('issuesPage.filters.blocked')}
                onChange={(value) => setFilter('blocked', value)}
                className="h-7.5 w-32 text-[13px]"
            />
        </FilterBar>
    );
}
