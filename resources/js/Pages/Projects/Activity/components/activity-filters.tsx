import { FilterSelect } from '@/components/filter-select';
import { router, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { filterParams, readParam } from '../activity-methods';
import type { Actor } from '../activity-types';

type ActivityFiltersProps = {
    projectId: string;
    actors: Actor[];
    types: string[];
};

/** Actor and event-type filter selects. The filters live in the URL, not in
 *  local state: each change pushes a fresh query string and refetches only
 *  the journal and its pagination. */
export function ActivityFilters({ projectId, actors, types }: ActivityFiltersProps) {
    const { url } = usePage();
    const { t } = useTranslation();

    const actorFilter = readParam(url, 'actor_id');
    const typeFilter = readParam(url, 'type');

    const actorOptions = actors.map((actor) => ({ value: String(actor.id), label: actor.name }));
    const typeOptions = types.map((type) => ({ value: type, label: t(`audit.types.${type}`) }));

    /** Pushes both filters as the full query string — the page param is never
     *  carried over, so changing a filter lands back on page 1. */
    const setFilter = (key: 'actor_id' | 'type', value: string) => {
        const next = filterParams(
            key === 'actor_id' ? value : actorFilter,
            key === 'type' ? value : typeFilter,
        );
        router.get(route('projects.activity', projectId), next, {
            preserveState: true,
            // Filters are read from the URL client-side: only the journal
            // and its pagination refetch.
            only: ['events', 'pagination'],
        });
    };

    return (
        <div className="mb-5 flex flex-wrap items-center gap-2" data-test="activity-filters">
            <FilterSelect
                testId="filter-select-actor"
                value={actorFilter}
                options={actorOptions}
                allLabel={t('audit.filters.allActors')}
                ariaLabel={t('audit.filters.actor')}
                onChange={(value) => setFilter('actor_id', value)}
                className="h-7.5 w-44 text-[13px]"
            />
            <FilterSelect
                testId="filter-select-type"
                value={typeFilter}
                options={typeOptions}
                allLabel={t('audit.filters.allTypes')}
                ariaLabel={t('audit.filters.type')}
                onChange={(value) => setFilter('type', value)}
                className="h-7.5 w-48 text-[13px]"
            />
        </div>
    );
}