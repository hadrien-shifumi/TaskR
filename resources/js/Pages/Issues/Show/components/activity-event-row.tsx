import { Button } from '@/components/ui/button';
import { MarkdownView } from '@/components/ui/markdown-view';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { ActivityChange, ActivityEvent, CommentItem } from '../show-types';
import { scrollToComment } from './comment-anchor';
import { formatDate } from './format';

/** Simple emoji per journalled event type; unknown types get a plain bullet. */
const typeIcons: Record<string, string> = {
    'issue.created': '✨',
    'issue.updated': '✏️',
    'issue.deleted': '🗑️',
    'issue.status_changed': '🔀',
    'issue.priority_changed': '⚡',
    'issue.assigned': '👤',
    'issue.unassigned': '👋',
    'issue.due_date_changed': '📅',
    'issue.estimate_changed': '⏱️',
    'issue.parent_set': '🔗',
    'issue.parent_removed': '✂️',
    'issue.archived': '📦',
    'issue.restored': '♻️',
    'comment.created': '💬',
    'comment.updated': '🗨️',
    'comment.deleted': '🗑️',
    'time_entry.created': '⏱️',
    'time_entry.updated': '🕒',
    'time_entry.deleted': '🗑️',
    'project.created': '📁',
    'project.updated': '✏️',
    'project.archived': '📦',
    'project.unarchived': '📂',
    'project.deleted': '🗑️',
    'knowledge_page.created': '📄',
    'knowledge_page.updated': '✏️',
    'knowledge_page.deleted': '🗑️',
    'knowledge_page.restored': '♻️',
};

/**
 * Metadata keys journalled alongside the real field diffs. They identify the
 * event's target (an id, a counter) — never something the user changed — so
 * they are not rendered as `field before → after` lines.
 */
const technicalFields = new Set(['comment_id', 'time_entry_id', 'comments_count', 'time_entries_count']);

/** Comment events whose body is reachable through the comments thread. */
const commentTypes = new Set(['comment.created', 'comment.updated', 'comment.deleted']);

/**
 * Free-text values render as a bounded excerpt: the timeline stays a
 * glanceable summary of the event, the journal keeps the full text.
 */
const MAX_VALUE_CHARS = 50;

function truncateValue(value: string): string {
    if (value.length <= MAX_VALUE_CHARS) {
        return value;
    }

    return `${value.slice(0, MAX_VALUE_CHARS).trimEnd()}…`;
}

/** Null or emptied values render as the localized "empty" marker. */
function formatChangeValue(value: unknown, emptyLabel: string): string {
    if (value === null || value === undefined || value === '') {
        return emptyLabel;
    }

    return truncateValue(String(value));
}

/** A before → after pair, as opposed to a flat added/removed list. */
function isChangePair(value: unknown): value is ActivityChange {
    return typeof value === 'object' && value !== null && 'before' in value && 'after' in value;
}

/** "1 Nov 2026 at 14:32" — the timeline needs the time, not only the day. */
function formatDateTime(date: string | null): string {
    if (!date) return '';
    const parsed = new Date(date);
    const time = parsed.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });

    return `${formatDate(date)} · ${time}`;
}

type ActivityEventRowProps = {
    event: ActivityEvent;
    /**
     * Jump handler for a live comment: opens the comments accordion if
     * needed, then scrolls and flashes the target row. Returns false when
     * the comment is unreachable (deleted, or no comments thread on the
     * page) so the row falls back to its own snapshot. When omitted, the
     * row scrolls the DOM anchor directly (project activity page).
     */
    onJumpToComment?: (commentId: string) => boolean;
    /**
     * Comments loaded on the page: a `comment.created` event shows a
     * bounded excerpt of the body looked up by its id. Omitted on feeds
     * without a thread (project activity), where the journal carries no
     * body at all.
     */
    comments?: CommentItem[];
};

/**
 * One timeline line: emoji by type, i18n type label, actor name (or
 * "System"), formatted date and the field-by-field before → after changes.
 * The creation event is a summary line — the title alone, truncated, never
 * the full description. Comment events carry no body: a live comment is
 * reached through its anchor in the thread, a deleted one expands the
 * journal snapshot; a created one shows a bounded excerpt when its thread
 * is loaded on the page. The toggle appears only when the click can reveal
 * something — a live comment in the loaded thread or a journal snapshot —
 * so a feed without a thread never offers a dead control. Shared between
 * the issue page and the board's issue modal.
 */
export function ActivityEventRow({ event, onJumpToComment, comments }: ActivityEventRowProps) {
    const { t } = useTranslation();
    const [expanded, setExpanded] = useState(false);
    const actorName = event.actor?.name ?? t('audit.system');

    const isComment = commentTypes.has(event.type);
    const snapshot = isComment ? (event.changes.body as ActivityChange | undefined)?.before : undefined;
    const hasSnapshot = typeof snapshot === 'string' && snapshot !== '';

    // The creation event is summarized to its title: the description and
    // the other created fields stay in the journal, out of the timeline.
    const isCreation = event.type === 'issue.created';
    const creationTitle = isCreation ? (event.changes.title as ActivityChange | undefined)?.after : undefined;

    // A created comment shows a bounded excerpt of its body, looked up in
    // the thread loaded on the page.
    const snippet = event.type === 'comment.created' && event.commentId !== null
        ? comments?.find((comment) => comment.id === event.commentId)?.body
        : undefined;

    // The toggle is offered only when the click can reveal something: the
    // journal snapshot of a deleted comment, or a live comment in the
    // thread loaded on the page. A feed without a thread carries no body
    // for created/updated comments — those rows stay plain event lines
    // rather than offering a control that expands to nothing.
    const commentIsLive = comments !== undefined && event.commentId !== null
        && comments.some((comment) => comment.id === event.commentId);

    const changes = Object.entries(event.changes).filter(
        ([field]) => !technicalFields.has(field) && !(isComment && field === 'body'),
    );

    const toggleComment = () => {
        if (!expanded && event.commentId !== null) {
            // The comment is on the page: open the comments accordion if
            // needed, then scroll and flash it instead of duplicating its
            // body in the timeline.
            const jumped = onJumpToComment !== undefined
                ? onJumpToComment(event.commentId)
                : scrollToComment(event.commentId);

            if (jumped) {
                return;
            }
        }

        setExpanded((value) => !value);
    };

    return (
        <li data-test="activity-event-row" className="flex gap-3 py-3.5">
            <span aria-hidden className="mt-0.5 text-base leading-none">
                {typeIcons[event.type] ?? '•'}
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-baseline gap-x-2">
                    <span data-test="activity-event-type" className="text-[13px] font-medium">
                        {t(`audit.types.${event.type}`)}
                    </span>
                    <span data-test="activity-event-actor" className="text-[13px] text-muted-foreground">{actorName}</span>
                    <span data-test="activity-event-date" className="text-xs text-muted-foreground">
                        {formatDateTime(event.createdAt)}
                    </span>
                </div>
                {isCreation && typeof creationTitle === 'string' ? (
                    <p data-test="activity-event-title" className="mt-1 text-xs text-muted-foreground">
                        {truncateValue(creationTitle)}
                    </p>
                ) : null}
                {typeof snippet === 'string' && snippet !== '' ? (
                    <p data-test="activity-comment-snippet" className="mt-1 text-xs text-muted-foreground">
                        {truncateValue(snippet)}
                    </p>
                ) : null}
                {isComment && (hasSnapshot || commentIsLive) ? (
                    <Button
                        type="button"
                        variant="ghost"
                        size="xs"
                        data-test="activity-comment-toggle"
                        aria-expanded={expanded}
                        className="mt-1 -ml-2 text-xs text-muted-foreground"
                        onClick={toggleComment}
                    >
                        {expanded ? <ChevronDown aria-hidden /> : <ChevronRight aria-hidden />}
                        {expanded ? t('audit.hideComment') : t('audit.viewComment')}
                    </Button>
                ) : null}
                {isComment && expanded && hasSnapshot ? (
                    <div
                        data-test="activity-comment-snapshot"
                        className="mt-1.5 rounded-md border bg-muted/40 px-3 py-2"
                    >
                        <MarkdownView value={snapshot} className="text-[13px]" />
                    </div>
                ) : null}
                {!isCreation && changes.length > 0 ? (
                    <ul data-test="activity-event-changes" className="mt-1 space-y-0.5">
                        {changes.map(([field, change]) => (
                            <li key={field} className="text-xs text-muted-foreground">
                                <span className="font-mono">{field}</span>{' '}
                                {isChangePair(change)
                                    ? t('audit.beforeAfter', {
                                        before: formatChangeValue(change.before, t('audit.emptyValue')),
                                        after: formatChangeValue(change.after, t('audit.emptyValue')),
                                    })
                                    : t('audit.listChange', {
                                        values: Array.isArray(change)
                                            ? change.join(', ')
                                            : formatChangeValue(change, t('audit.emptyValue')),
                                    })}
                            </li>
                        ))}
                    </ul>
                ) : null}
            </div>
        </li>
    );
}
