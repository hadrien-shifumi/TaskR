import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { Pagination } from '../member-activity-types';

type MemberActivityPaginationProps = {
    projectId: string;
    memberId: number;
    pagination: Pagination;
};

/** Previous / next controls under the journal; a single-page journal renders
 *  nothing. Paging refetches only the events and this meta. */
export function MemberActivityPagination({ projectId, memberId, pagination }: MemberActivityPaginationProps) {
    const { t } = useTranslation();

    /** Navigates to a page of the member's journal, preserving the page
     *  position across pagination. */
    const goToPage = (page: number) => {
        router.get(
            route('projects.memberActivity', { project: projectId, member: memberId }),
            { page: String(page) },
            {
                preserveState: true,
                // Only the journal and its pagination refetch.
                only: ['events', 'pagination'],
            },
        );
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
            <span className="text-sm text-muted-foreground" data-test="activity-pagination-counter">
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
                <ChevronRight aria-hidden />
                {t('audit.pagination.next')}
            </Button>
        </div>
    );
}
