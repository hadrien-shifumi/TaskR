import { BookOpen, ListChecks, MessageSquare } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { TFunction } from 'i18next';
import type { MentionSource } from './index-types';

/** One discreet icon per source, the ones of the navigation: the comment bubble, the issues list, the knowledge book. */
export const SOURCE_ICONS: Record<MentionSource, LucideIcon> = {
    comment: MessageSquare,
    issue: ListChecks,
    knowledge_page: BookOpen,
};

/** Relative time label of a mention ("just now", "5 min ago"…). */
export function mentionTime(date: string, t: TFunction): string {
    const seconds = Math.max(0, Math.round((Date.now() - new Date(date).getTime()) / 1000));
    if (seconds < 60) return t('mentions.time.justNow');
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return t('mentions.time.minAgo', { count: minutes });
    const hours = Math.round(minutes / 60);
    if (hours < 24) return t('mentions.time.hoursAgo', { count: hours });
    const days = Math.round(hours / 24);
    if (days < 30) return t('mentions.time.daysAgo', { count: days });
    return t('mentions.time.onDate', { date: new Date(date).toLocaleDateString() });
}
