import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { filterParams } from '../archives-methods';
import type { ArchivedFilters, Pagination } from '../archives-types';

type ArchivesPaginationProps = {
    projectId: string;
    pagination: Pagination;
    filters: ArchivedFilters;
};

/** Previous / next controls under the table; a single-page archive renders
 *  nothing. Paging keeps the active filters, and the fetch refetches only
 *  the table and this meta. */
export function ArchivesPagination({ projectId, pagination, filters }: ArchivesPaginationProps) {
    const { t } = useTranslation();

    /** Navigates to a page, keeping the active filters. */
    const goToPage = (page: number) => {
        router.get(
            route('projects.archives', projectId),
            { page: String(page), ...filterParams(filters) },
            { preserveState: true, only: ['issues', 'pagination', 'filters'] },
        );
    };

    if (pagination.lastPage <= 1) {
        return null;
    }

    return (
        <div className="mt-4 flex items-center justify-between">
            <p className="text-sm text-muted-foreground">
                {t('projectArchives.pagination.showing', {
                    from: pagination.from,
                    to: pagination.to,
                    total: pagination.total,
                })}
            </p>
            <div className="flex items-center gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={pagination.currentPage <= 1}
                    onClick={() => goToPage(pagination.currentPage - 1)}
                    data-test="archives-pagination-prev"
                >
                    <ChevronLeft aria-hidden />
                    {t('projectArchives.pagination.previous')}
                </Button>
                <span className="text-sm text-muted-foreground">
                    {t('projectArchives.pagination.page', {
                        current: pagination.currentPage,
                        last: pagination.lastPage,
                    })}
                </span>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={pagination.currentPage >= pagination.lastPage}
                    onClick={() => goToPage(pagination.currentPage + 1)}
                    data-test="archives-pagination-next"
                >
                    {t('projectArchives.pagination.next')}
                    <ChevronRight aria-hidden />
                </Button>
            </div>
        </div>
    );
}