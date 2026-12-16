import { useTranslation } from 'react-i18next';

/** Empty state of the mentions page: nothing has mentioned the user yet. */
export function MentionsEmpty() {
    const { t } = useTranslation();

    return (
        <div className="rounded-xl border bg-card p-8 text-center" data-test="mentions-empty">
            <p className="text-sm font-medium">{t('mentions.empty')}</p>
            <p className="mt-1 text-sm text-muted-foreground">{t('mentions.emptyHint')}</p>
        </div>
    );
}
