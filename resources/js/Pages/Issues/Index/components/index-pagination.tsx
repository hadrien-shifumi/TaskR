import { Button } from '@/components/ui/button';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';

type IndexPaginationProps = {
    currentPage: number;
    lastPage: number;
    filteredTotal: number;
    /** Navigates to a list page, keeping every active filter and the sort. */
    goToPage: (target: number) => void;
};

/** Prev/next bar of the list view, hidden while a single page holds
 *  the whole filtered selection. */
export function IndexPagination({ currentPage, lastPage, filteredTotal, goToPage }: IndexPaginationProps) {
    const { t } = useTranslation();

    if (lastPage <= 1) {
        return null;
    }

    return (
        <nav
            aria-label={t('issuesPage.pagination.aria')}
            data-test="issues-pagination"
            className="mt-4 flex flex-col items-center gap-2.5 sm:flex-row sm:justify-between"
        >
            <Button
                variant="outline"
                size="sm"
                disabled={currentPage <= 1}
                onClick={() => goToPage(currentPage - 1)}
                data-test="issues-pagination-prev"
                className="w-full justify-center sm:w-auto"
            >
                <ChevronLeft aria-hidden />
                {t('issuesPage.pagination.previous')}
            </Button>
            <span className="order-first text-center text-sm text-muted-foreground tabular-nums" data-test="issues-pagination-counter">
                {t('issuesPage.pagination.page', {
                    current: currentPage,
                    last: lastPage,
                    total: filteredTotal,
                })}
            </span>
            <Button
                variant="outline"
                size="sm"
                disabled={currentPage >= lastPage}
                onClick={() => goToPage(currentPage + 1)}
                data-test="issues-pagination-next"
                className="w-full justify-center sm:w-auto"
            >
                {t('issuesPage.pagination.next')}
                <ChevronRight aria-hidden />
            </Button>
        </nav>
    );
}
