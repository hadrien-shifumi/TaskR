import { displayThreadTitle } from '@/lib/chat';
import { formatRelativeDate } from '@/lib/format-date';
import { Link } from '@inertiajs/react';
import { MessageSquare } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { ThreadItem } from '../index-types';

type IndexThreadsListProps = {
    threads: ThreadItem[];
};

/** The conversations of the current user, most recently active first, or
 *  the empty state when there is none yet. */
export function IndexThreadsList({ threads }: IndexThreadsListProps) {
    const { t } = useTranslation();

    return (
        <>
            {threads.length === 0 ? (
                <div className="rounded-xl border bg-card p-8 text-center" data-test="chatbot-threads-empty">
                    <p className="text-sm font-medium">{t('chatbotPage.emptyThreads')}</p>
                    <p className="mt-1 text-sm text-muted-foreground">{t('chatbotPage.emptyThreadsHint')}</p>
                </div>
            ) : (
                <ul
                    className="divide-y rounded-xl border bg-card"
                    data-test="chatbot-threads-list"
                    aria-label={t('chatbotPage.threadsListLabel')}
                >
                    {threads.map((thread) => (
                        <li key={thread.id}>
                            <Link
                                href={route('chatbot.show', thread.id)}
                                data-test="chatbot-thread-row"
                                className="flex items-center gap-3 p-4 transition-colors hover:bg-secondary/60"
                            >
                                <MessageSquare aria-hidden className="size-4 shrink-0 text-muted-foreground" />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-[13.5px] font-medium">
                                        {displayThreadTitle(thread.title, t('chatbotPage.untitledThread'))}
                                    </span>
                                </span>
                                <span className="shrink-0 text-xs text-muted-foreground">
                                    {formatRelativeDate(thread.updatedAt)}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
