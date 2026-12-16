import { useTranslation } from 'react-i18next';

type IndexEmptyStateProps = {
    /** Whether URL filters are active — switches the empty wording. */
    hasActiveFilters: boolean;
    /** Wrapper classes — the kanban and list variants differ slightly. */
    className: string;
};

/** Shared empty-state block of the list and kanban views. */
export function IndexEmptyState({ hasActiveFilters, className }: IndexEmptyStateProps) {
    const { t } = useTranslation();

    return (
        <div data-test="issues-empty" className={className}>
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
