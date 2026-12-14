import { Button } from '@/components/ui/button';
import { router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { filterParams, readParam } from '../activity-methods';
import type { Pagination } from '../activity-types';

type ActivityPaginationProps = {
    projectId: string;
    pagination: Pagination;
};

/** Previous / next controls under the journal; a single-page journal renders
 *  nothing. Paging keeps the active filters, and the fetch refetches only
 *  the journal and this meta. */
export function ActivityPagination({ projectId, pagination }: ActivityPaginationProps) {
    const { url } = usePage();
    const { t } = useTranslation();

    const actorFilter = readParam(url, 'actor_id');
    const typeFilter = readParam(url, 'type');

    /** Navigates to a page, keeping the active filters. */
    const goToPage = (page: number) => {
        const params = { page: String(page), ...filterParams(actorFilter, typeFilter) };
        router.get(route('projects.activity', projectId), params, {
            preserveState: true,
            only: ['events', 'pagination'],
        });
    };

    if (pagination.lastPage <= 1) {
        return null;
    }

    return (
        <div className="mt-4 flex items-center justify-end gap-2" data-test="activity-pagination">
            <Button
                variant="outline"
                size="sm"
                disabled={pagination.currentPage <= 1}
                onClick={() => goToPage(pagination.currentPage - 1)}
                data-test="activity-pagination-prev"
            >
                <ChevronLeft aria-hidden />
                {t('audit.pagination.previous')}
            </Button>
            <span
                className="text-sm text-muted-foreground"
                data-test="activity-pagination-counter"
            >
                {t('audit.pagination.page', {
                    current: pagination.currentPage,
                    last: pagination.lastPage,
                    total: pagination.total,
                })}
            </span>
            <Button
                variant="outline"
                size="sm"
                disabled={pagination.currentPage >= pagination.lastPage}
                onClick={() => goToPage(pagination.currentPage + 1)}
                data-test="activity-pagination-next"
            >
                {t('audit.pagination.next')}
                <ChevronRight aria-hidden />
            </Button>
        </div>
    );
}