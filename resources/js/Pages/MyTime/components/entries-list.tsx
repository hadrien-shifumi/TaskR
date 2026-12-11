import { Button } from '@/components/ui/button';
import { X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { TimeEntryRow } from '@/types';
import { formatDate } from '@/lib/format-date';
import { formatDuration } from '@/lib/format-duration';
import { EntryDetailDialog } from './entry-detail-dialog';

type EntriesListProps = {
    entries: TimeEntryRow[];
    /** Issue row of the weekly grid currently filtered; null = no filter. */
    activeIssueId?: string | null;
    /** Clears the active filter, back to the full entries list. */
    onClearFilter?: () => void;
    /** Manager's team view: nobody edits or deletes here, not even their
     *  own entries — and each entry names its author. */
    readOnly?: boolean;
};

/**
 * The week's entries as a responsive card grid — one card on phones, up to
 * six on wide screens — each card carrying the ticket title and its
 * duration · date only. A card click opens the entry dialog: the issue the
 * entry belongs to, its note, and the author-only edit / delete controls
 * (the existing issue endpoints, so a mutation lands back here with the
 * standard confirmation flash). When an issue is filtered through the
 * weekly grid, only its cards are shown, with a clear control. In the
 * manager's read-only team view the mutation controls never render.
 */
export function EntriesList({ entries, activeIssueId, onClearFilter, readOnly = false }: EntriesListProps) {
    const { t } = useTranslation();
    const [detailId, setDetailId] = useState<string | null>(null);

    const visibleEntries = activeIssueId ? entries.filter((entry) => entry.issueId === activeIssueId) : entries;
    const detailEntry = visibleEntries.find((entry) => entry.id === detailId) ?? null;

    return (
        <section>
            <h2 className="mb-2 text-[15px] font-semibold tracking-tight">{t('myTime.entriesTitle')}</h2>
            {activeIssueId ? (
                <div className="mb-2 flex items-center justify-between gap-2 rounded-xl border bg-muted/50 px-4 py-2" data-test="entries-filtered">
                    <p className="min-w-0 truncate text-sm font-medium" data-test="entries-filtered-title">
                        {t('myTime.entriesFilteredBy', { title: visibleEntries[0]?.issueTitle ?? '' })}
                    </p>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        onClick={onClearFilter}
                        aria-label={t('myTime.clearFilter')}
                        data-test="entries-filter-clear"
                    >
                        <X aria-hidden />
                    </Button>
                </div>
            ) : null}
            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6" data-test="entries-list">
                {visibleEntries.map((entry) => (
                    <li key={entry.id} className="h-full">
                        <button
                            type="button"
                            onClick={() => setDetailId(entry.id)}
                            data-test="entry-card"
                            className="flex h-full w-full flex-col items-start gap-1 rounded-xl border bg-card p-3 text-left transition-colors hover:bg-muted/50"
                        >
                            <span className="line-clamp-2 text-[13px] font-medium leading-snug break-words">{entry.issueTitle}</span>
                            <span className="font-mono text-xs text-muted-foreground tabular-nums">
                                {formatDuration(entry.hours)} · {formatDate(entry.workedAt)}
                            </span>
                            {readOnly ? (
                                <span className="text-xs text-muted-foreground" data-test="entry-author">
                                    {t('myTime.byAuthor', { name: entry.authorName ?? '' })}
                                </span>
                            ) : null}
                        </button>
                    </li>
                ))}
                {visibleEntries.length === 0 ? (
                    <li className="col-span-full rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground" data-test="entries-empty">
                        {t('myTime.entriesEmpty')}
                    </li>
                ) : null}
            </ul>
            <EntryDetailDialog entry={detailEntry} onClose={() => setDetailId(null)} readOnly={readOnly} />
        </section>
    );
}