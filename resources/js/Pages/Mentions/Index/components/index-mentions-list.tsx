import { Avatar } from '@/components/issue-badges';
import { Badge } from '@/components/ui/badge';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { mentionTime, SOURCE_ICONS } from '../index-methods';
import type { MentionItem } from '../index-types';

type MentionsListProps = {
    /** Mentions of the account, unread first. */
    mentions: MentionItem[];
};

/**
 * The mentions feed: one clickable row per mention. Clicking a row marks
 * it read server-side and lands on that source.
 */
export function MentionsList({ mentions }: MentionsListProps) {
    const { t } = useTranslation();

    const openMention = (mentionId: string) => {
        router.post(route('mentions.read', mentionId));
    };

    return (
        <ul className="divide-y rounded-xl border bg-card" data-test="mentions-list">
            {mentions.map((mention) => {
                const SourceIcon = SOURCE_ICONS[mention.sourceType];

                return (
                    <li key={mention.id}>
                        <button
                            type="button"
                            data-test="mention-row"
                            data-source={mention.sourceType}
                            data-unread={mention.readAt === null ? 'true' : undefined}
                            onClick={() => openMention(mention.id)}
                            className="flex w-full items-start gap-3 p-4 text-left transition-colors hover:bg-secondary/60"
                        >
                            <Avatar name={mention.authorName} />
                            <span className="min-w-0 flex-1">
                                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span className="text-[13px] font-medium">{mention.authorName}</span>
                                    <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                        <SourceIcon
                                            aria-hidden
                                            className="size-3.5 shrink-0"
                                            data-test="mention-source-icon"
                                        />
                                        {t(`mentions.in.${mention.sourceType}`)}
                                    </span>
                                    <span className="text-[13px] font-medium text-primary">
                                        {mention.sourceTitle}
                                    </span>
                                    {mention.readAt === null ? (
                                        <Badge data-test="mention-unread-badge">{t('mentions.unread')}</Badge>
                                    ) : null}
                                </span>
                                <span className="mt-1 line-clamp-2 block text-[13.5px] text-muted-foreground">
                                    {mention.excerpt}
                                </span>
                            </span>
                            <span className="shrink-0 text-xs text-muted-foreground">
                                {mention.createdAt ? mentionTime(mention.createdAt, t) : ''}
                            </span>
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}
