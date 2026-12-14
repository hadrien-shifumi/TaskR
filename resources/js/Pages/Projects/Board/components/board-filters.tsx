import { Avatar } from '@/components/issue-badges';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Rows3, User } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { ProjectPerson } from '../board-types';

type BoardFiltersProps = {
    filters: Record<string, string>;
    /** Sets one URL filter (assignee, group); an empty value removes the param. */
    onFilterChange: (key: string, value: string) => void;
    projectPeople: ProjectPerson[];
    currentUserId: number | null;
};

/**
 * The board-specific filter controls of the filter bar: the assignee
 * filter and the swimlane grouping. URL-driven: every change navigates
 * the board, the selects read the current value back from the props.
 */
export function BoardFilters({ filters, onFilterChange, projectPeople, currentUserId }: BoardFiltersProps) {
    const { t } = useTranslation();
    const currentAssignee = filters.assignee ?? '';
    /** Trigger label of the assignee filter. SelectValue carries no children
     *  to fall back on — Base UI renders the raw value (the user id) by
     *  itself — so the label is resolved here from the URL filter. */
    const assigneeLabel =
        currentAssignee === ''
            ? t('projectBoard.allAssignees')
            : currentAssignee === String(currentUserId)
              ? t('projectBoard.me')
              : projectPeople.find((person) => String(person.id) === currentAssignee)?.name ??
                currentAssignee;
    const groupByParent = filters.group === 'parent';

    return (
        <>
            <Select
                value={currentAssignee || 'all'}
                onValueChange={(value) => onFilterChange('assignee', value ?? '')}
            >
                <SelectTrigger
                    className="h-7.5 w-40 text-[13px]"
                    aria-label={t('projectBoard.filterByAssignee')}
                    data-test="board-assignee-filter"
                >
                    <User className="size-3.5 text-muted-foreground" aria-hidden />
                    <SelectValue>{assigneeLabel}</SelectValue>
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="all">{t('projectBoard.allAssignees')}</SelectItem>
                    {currentUserId !== null ? (
                        <SelectItem value={String(currentUserId)} data-test="board-filter-me">
                            {t('projectBoard.me')}
                        </SelectItem>
                    ) : null}
                    {projectPeople
                        .filter((person) => person.id !== currentUserId)
                        .map((person) => (
                            <SelectItem key={person.id} value={String(person.id)}>
                                <span className="flex items-center gap-2">
                                    <Avatar name={person.name} className="size-4" />
                                    {person.name}
                                </span>
                            </SelectItem>
                        ))}
                </SelectContent>
            </Select>
            <Select
                value={groupByParent ? 'parent' : 'none'}
                onValueChange={(value) => onFilterChange('group', value ?? '')}
            >
                <SelectTrigger
                    className="h-7.5 w-44 text-[13px]"
                    aria-label={t('projectBoard.groupBy')}
                    data-test="board-group-by"
                >
                    <Rows3 className="size-3.5 text-muted-foreground" aria-hidden />
                    <SelectValue>
                        {groupByParent ? t('projectBoard.groupParent') : t('projectBoard.groupNone')}
                    </SelectValue>
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="none">{t('projectBoard.groupNone')}</SelectItem>
                    <SelectItem value="parent" data-test="board-group-parent">
                        {t('projectBoard.groupParent')}
                    </SelectItem>
                </SelectContent>
            </Select>
        </>
    );
}