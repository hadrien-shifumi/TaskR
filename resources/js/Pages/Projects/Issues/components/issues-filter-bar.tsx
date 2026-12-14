import { FilterBar } from '@/components/filter-bar';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { LIST_ONLY_PROPS, withFilter } from '../issues-methods';

type IssuesFilterBarProps = {
    projectId: string;
    filters: Record<string, string>;
    /** Rows currently displayed. */
    visible: number;
    /** Project total before any filter. */
    total: number;
};

/** Title / identifier search of the project tickets list. The query param
 *  follows the input after a short debounce; the filters live in the URL,
 *  not in local state. */
export function IssuesFilterBar({ projectId, filters, visible, total }: IssuesFilterBarProps) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(filters.q ?? '');

    // Debounced search: the query param follows the input with a beat.
    useEffect(() => {
        const timer = setTimeout(() => {
            if (search !== (filters.q ?? '')) {
                router.get(route('projects.issues', projectId), withFilter(filters, 'q', search), {
                    preserveState: true,
                    only: LIST_ONLY_PROPS,
                });
            }
        }, 300);
        return () => clearTimeout(timer);
    }, [search]);

    return (
        <FilterBar
            search={search}
            onSearchChange={setSearch}
            searchPlaceholder={t('projectBoard.searchPlaceholder')}
            searchAriaLabel={t('projectBoard.searchAria')}
            searchClassName="w-full sm:w-50"
            visible={visible}
            total={total}
        />
    );
}
