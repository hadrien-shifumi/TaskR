import {
    AvatarStack,
    BlockedBadge,
    KnowledgeBadge,
    OpenChildBadge,
    PriorityBadge,
    StatusBadge,
} from '@/components/issue-badges';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { Link } from '@inertiajs/react';
import { CornerLeftUp, ListTree, MoveRight, Play, Square } from 'lucide-react';
import { memo, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatShortDate } from '@/lib/format-date';
import type { BoardColumn, BoardIssue } from '../board-types';

type BoardCardProps = {
    issue: BoardIssue;
    column: Pick<BoardColumn, 'id' | 'name' | 'category'>;
    isDragging: boolean;
    otherColumns: Array<Pick<BoardColumn, 'id' | 'name'>>;
    /** Issues currently timed by the user — one timer may run per issue. */
    timedIssueIds: string[];
    buildIssueHref: (issueId: string) => string;
    onDragStart: (issueId: string) => void;
    onDragEnd: () => void;
    onRequestMove: (issue: BoardIssue, statusId: string) => void;
    onToggleTimer: (issue: BoardIssue) => void;
    /** False for a project Guest: the card never leaves its column. */
    canDrag: boolean;
    /** A child of the hovered parent card. */
    highlighted: boolean;
    /** Reports the hovered parent (null on leave) to highlight its children. */
    onHoverParent: (issueId: string | null) => void;
};

/**
 * One board card. Memoized: during a drag, the drag/over state lives in
 * the grid and re-renders it on every change of pointer target — the
 * cards themselves only re-render when their own issue or dragging flag
 * changes, keeping a busy board responsive.
 */
export const BoardCard = memo(function BoardCard({
    issue,
    column,
    isDragging,
    otherColumns,
    timedIssueIds,
    buildIssueHref,
    onDragStart,
    onDragEnd,
    onRequestMove,
    onToggleTimer,
    canDrag,
    highlighted,
    onHoverParent,
}: BoardCardProps) {
    const { t } = useTranslation();
    const isTiming = timedIssueIds.includes(issue.id);
    const progress = issue.childrenProgress;
    const isParent = progress.total > 0;
    const titleRef = useRef<HTMLAnchorElement>(null);
    const [titleClipped, setTitleClipped] = useState(false);

    // The title is clamped to two lines: track whether it actually overflows
    // (column width changes included) to enable the full-title tooltip.
    useLayoutEffect(() => {
        const element = titleRef.current;
        if (!element) return;
        const measure = () => setTitleClipped(element.scrollHeight > element.clientHeight + 1);
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, [issue.title]);

    return (
        <article
            draggable={canDrag}
            data-test={`board-card-${issue.id}`}
            data-highlighted={highlighted ? 'true' : undefined}
            onDragStart={(e) => {
                if (!canDrag) return;
                e.dataTransfer.setData('text/plain', issue.id);
                onDragStart(issue.id);
            }}
            onDragEnd={onDragEnd}
            onMouseEnter={isParent ? () => onHoverParent(issue.id) : undefined}
            onMouseLeave={isParent ? () => onHoverParent(null) : undefined}
            className={`flex ${canDrag ? 'cursor-grab' : ''} flex-col gap-2 rounded-lg border bg-card px-3 py-2.75 shadow-xs transition-shadow hover:border-primary/40 ${
                isDragging ? 'opacity-35' : ''
            } ${highlighted ? 'border-primary/60 ring-2 ring-primary/25' : ''}`}
        >
            {issue.parent ? (
                <Link
                    href={buildIssueHref(issue.parent.id)}
                    data-test={`board-card-parent-${issue.id}`}
                    title={t('projectBoard.parentOf', { title: issue.parent.title })}
                    className="flex min-w-0 items-center gap-1 text-[11px] text-muted-foreground hover:text-primary"
                >
                    <CornerLeftUp className="size-3 shrink-0" aria-hidden />
                    <span className="truncate">{issue.parent.title}</span>
                </Link>
            ) : null}
            <div className="flex items-start gap-2">
                <Tooltip>
                    <TooltipTrigger
                        // Only clipped titles get the tooltip: a fitting one
                        // would just echo what is already readable.
                        disabled={!titleClipped}
                        render={
                            <Link
                                ref={titleRef}
                                href={buildIssueHref(issue.id)}
                                className={`line-clamp-2 min-w-0 flex-1 text-[13.5px] leading-snug font-medium break-words hover:text-primary ${
                                    column.category === 'cancelled'
                                        ? 'font-normal text-muted-foreground line-through'
                                        : ''
                                }`}
                            >
                                {issue.title}
                            </Link>
                        }
                    />
                    <TooltipContent className="max-w-sm">{issue.title}</TooltipContent>
                </Tooltip>
                <button
                    type="button"
                    data-test={`board-card-timer-${issue.id}`}
                    aria-label={isTiming ? t('timer.stop') : t('timer.start')}
                    title={isTiming ? t('timer.stop') : t('timer.start')}
                    draggable={false}
                    onDragStart={(e) => e.stopPropagation()}
                    onClick={(e) => {
                        e.stopPropagation();
                        onToggleTimer(issue);
                    }}
                    className={`-mt-0.5 -mr-1 inline-flex size-6 shrink-0 cursor-pointer items-center justify-center rounded-md outline-none hover:bg-accent ${
                        isTiming ? 'bg-primary/15 text-primary' : 'text-muted-foreground'
                    }`}
                >
                    {isTiming ? <Square className="size-3" /> : <Play className="size-3" />}
                </button>
            </div>
            {isParent ? (
                <div
                    data-test={`board-card-progress-${issue.id}`}
                    className="flex items-center gap-2"
                    title={t('projectBoard.childrenProgress', { done: progress.done, total: progress.total })}
                >
                    <div className="h-1 flex-1 overflow-hidden rounded-full bg-muted">
                        <div
                            className="h-full rounded-full bg-success"
                            style={{ width: `${Math.round((progress.done / progress.total) * 100)}%` }}
                        />
                    </div>
                    <span className="flex items-center gap-1 font-mono text-[11px] text-muted-foreground tabular-nums">
                        <ListTree className="size-3" aria-hidden />
                        {progress.done}/{progress.total}
                    </span>
                </div>
            ) : null}
            <div
                className="flex min-h-5.5 flex-wrap items-center gap-2"
                onDragStart={(e) => e.stopPropagation()}
            >
                <StatusBadge name={column.name} category={column.category} />
                <BlockedBadge blocked={issue.blocked} unblockable={issue.unblockable} />
                <OpenChildBadge hasOpenChild={issue.hasOpenChild} statusCategory={column.category} />
                <KnowledgeBadge count={issue.knowledgePagesCount} titles={issue.knowledgePageTitles} />
                <PriorityBadge priority={issue.priority} />
            </div>
            <div
                className="mt-1 flex min-h-6 items-center gap-2"
                onDragStart={(e) => e.stopPropagation()}
            >
                {issue.dueDate ? (
                    <span
                        className={`font-mono text-[11px] tabular-nums ${
                            issue.overdue
                                ? 'font-medium text-destructive'
                                : 'text-muted-foreground'
                        }`}
                    >
                        {formatShortDate(issue.dueDate)}
                    </span>
                ) : null}
                <span className="flex">
                    <AvatarStack people={issue.assignees} />
                </span>
                <DropdownMenu>
                    <DropdownMenuTrigger
                        aria-label={t('projectBoard.moveToAria', { title: issue.title })}
                        className="inline-flex h-6 cursor-pointer items-center gap-1 rounded-md px-1.5 font-mono text-[11px] text-muted-foreground outline-none hover:bg-accent hover:text-foreground"
                    >
                        <MoveRight className="size-3" />
                        {t('projectBoard.moveTo')}
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuGroup>
                            <DropdownMenuLabel>{t('projectBoard.moveTo')}</DropdownMenuLabel>
                            <DropdownMenuSeparator />
                            {otherColumns.map((candidate) => (
                                <DropdownMenuItem
                                    key={candidate.id}
                                    onClick={() => onRequestMove(issue, candidate.id)}
                                >
                                    {candidate.name}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuGroup>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </article>
    );
});