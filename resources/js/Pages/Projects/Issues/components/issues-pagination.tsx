import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { LIST_ONLY_PROPS, pageParams } from '../issues-methods';

type IssuesPaginationProps = {
    projectId: string;
    filters: Record<string, string>;
    page: number;
    lastPage: number;
    /** Tickets matching the filters. */
    total: number;
};

/** Previous / next controls under the list; a single page renders nothing.
 *  Paging keeps the active filters and refetches only the list props. */
export function IssuesPagination({
    projectId,
    filters,
    page,
    lastPage,
    total,
}: IssuesPaginationProps) {
    const { t } = useTranslation();

    if (lastPage <= 1) {
        return null;
    }

    /** Navigates to a list page, keeping every active filter. */
    const goToPage = (target: number) => {
        router.get(route('projects.issues', projectId), pageParams(filters, target), {
            preserveState: true,
            only: LIST_ONLY_PROPS,
        });
    };

    return (
        <nav
            aria-label={t('issuesPage.pagination.aria')}
            data-test="issues-pagination"
            className="mt-4 flex flex-col items-center gap-2.5 sm:flex-row sm:justify-between"
        >
            <Button
                variant="outline"
                size="sm"
                disabled={page <= 1}
                onClick={() => goToPage(page - 1)}
                data-test="issues-pagination-prev"
                className="w-full justify-center sm:w-auto"
            >
                <ChevronLeft aria-hidden />
                {t('issuesPage.pagination.previous')}
            </Button>
            <span className="order-first text-center text-sm text-muted-foreground tabular-nums" data-test="issues-pagination-counter">
                {t('issuesPage.pagination.page', {
                    current: page,
                    last: lastPage,
                    total,
                })}
            </span>
            <Button
                variant="outline"
                size="sm"
                disabled={page >= lastPage}
                onClick={() => goToPage(page + 1)}
                data-test="issues-pagination-next"
                className="w-full justify-center sm:w-auto"
            >
                {t('issuesPage.pagination.next')}
                <ChevronRight aria-hidden />
            </Button>
        </nav>
    );
}
