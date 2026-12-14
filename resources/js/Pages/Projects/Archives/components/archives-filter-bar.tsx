import { FilterSelect } from '@/components/filter-select';
import { Input } from '@/components/ui/input';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { PRIORITY_OPTIONS, filterParams } from '../archives-methods';
import type { ArchivedFilters } from '../archives-types';

type ArchivesFilterBarProps = {
    projectId: string;
    filters: ArchivedFilters;
    statuses: { id: string; name: string; category: string }[];
    members: { id: number; name: string }[];
    total: number;
};

/** Status, priority, assignee and archived-range filters, plus the running
 *  total. The filters live in the URL, not in local state: each change
 *  pushes a fresh query string and refetches only the table, its
 *  pagination and the filters. */
export function ArchivesFilterBar({
    projectId,
    filters,
    statuses,
    members,
    total,
}: ArchivesFilterBarProps) {
    const { t } = useTranslation();

    const statusOptions = statuses.map((status) => ({ value: status.id, label: status.name }));
    const priorityOptions = PRIORITY_OPTIONS.map((priority) => ({
        value: priority,
        label: t(`priority.${priority}`),
    }));
    const assigneeOptions = members.map((member) => ({ value: String(member.id), label: member.name }));

    /** Sets one filter field; an empty value removes its param and resets
     *  to page 1, so filtered URLs stay clean and shareable. */
    const setFilter = (field: keyof ArchivedFilters, value: string) => {
        router.get(route('projects.archives', projectId), filterParams({ ...filters, [field]: value }), {
            preserveState: true,
            only: ['issues', 'pagination', 'filters'],
        });
    };

    return (
        <div className="mb-3.5 flex flex-wrap items-center gap-2" data-test="archives-filter-bar">
            <FilterSelect
                testId="archives-filter-status"
                value={filters.status}
                options={statusOptions}
                allLabel={t('projectArchives.filters.allStatuses')}
                onChange={(value) => setFilter('status', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <FilterSelect
                testId="archives-filter-priority"
                value={filters.priority}
                options={priorityOptions}
                allLabel={t('projectArchives.filters.allPriorities')}
                onChange={(value) => setFilter('priority', value)}
                className="h-7.5 w-32 text-[13px]"
            />
            <FilterSelect
                testId="archives-filter-assignee"
                value={filters.assignee}
                options={assigneeOptions}
                allLabel={t('projectArchives.filters.allAssignees')}
                onChange={(value) => setFilter('assignee', value)}
                className="h-7.5 w-36 text-[13px]"
            />
            <label className="flex items-center gap-1.5 text-[13px] text-muted-foreground">
                <span>{t('projectArchives.filters.archivedFrom')}</span>
                <Input
                    type="date"
                    value={filters.archivedFrom}
                    onChange={(e) => setFilter('archivedFrom', e.target.value)}
                    data-test="archives-filter-from"
                    className="h-7.5 w-36 text-[13px]"
                />
            </label>
            <span className="text-muted-foreground">—</span>
            <label className="flex items-center gap-1.5 text-[13px] text-muted-foreground">
                <span>{t('projectArchives.filters.archivedTo')}</span>
                <Input
                    type="date"
                    value={filters.archivedTo}
                    onChange={(e) => setFilter('archivedTo', e.target.value)}
                    data-test="archives-filter-to"
                    className="h-7.5 w-36 text-[13px]"
                />
            </label>
            <span className="ml-auto font-mono text-[13px] text-muted-foreground tabular-nums">
                {total}
            </span>
        </div>
    );
}