import { useTranslation } from 'react-i18next';

type IssuesEmptyStateProps = {
    /** True when the empty list comes from the active filters rather than
     *  from a project that never held anything. */
    hasActiveFilters: boolean;
};

/** The project has no ticket — or the filters matched nothing, which reads
 *  differently. */
export function IssuesEmptyState({ hasActiveFilters }: IssuesEmptyStateProps) {
    const { t } = useTranslation();

    return (
        <div data-test="issues-empty" className="rounded-xl border bg-card px-5 py-10 text-center">
            <p className="font-medium">
                {hasActiveFilters ? t('issuesPage.emptyFiltered') : t('issuesPage.empty')}
            </p>
            <p className="mt-1 text-sm text-muted-foreground">
                {hasActiveFilters
                    ? t('issuesPage.emptyFilteredHint')
                    : t('issuesPage.emptyHint')}
            </p>
        </div>
    );
}
