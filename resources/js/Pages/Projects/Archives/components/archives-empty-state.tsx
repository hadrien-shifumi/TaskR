import { useTranslation } from 'react-i18next';

type ArchivesEmptyStateProps = {
    /** True when the empty list comes from the active filters rather than
     *  from an archive that never held anything. */
    hasActiveFilters: boolean;
};

/** The archive is empty — or the filters matched nothing, which reads
 *  differently. */
export function ArchivesEmptyState({ hasActiveFilters }: ArchivesEmptyStateProps) {
    const { t } = useTranslation();

    return (
        <p
            className="rounded-lg border border-dashed px-4 py-10 text-center text-sm text-muted-foreground"
            data-test="archives-empty"
        >
            {hasActiveFilters ? t('projectArchives.emptyFiltered') : t('projectArchives.empty')}
        </p>
    );
}