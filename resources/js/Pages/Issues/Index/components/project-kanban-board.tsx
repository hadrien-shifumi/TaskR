import { AvatarStack, BlockedBadge, KnowledgeBadge, OpenChildBadge, PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Banner } from '@/components/banner';
import { Badge } from '@/components/ui/badge';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Link, router } from '@inertiajs/react';
import { MoveRight } from 'lucide-react';
import { memo, useCallback, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatShortDate } from '@/lib/format-date';
import { CascadeMoveDialog, pendingDescendantsCount } from '@/components/cascade-move-dialog';
import type { KanbanIssue, ProjectBoard } from '../index-types';

type ProjectKanbanBoardProps = {
    board: ProjectBoard;
};

/** A column of the board, minus the issues — the move menu source. */
type ColumnRef = { id: string; name: string; category: string };

type KanbanCardProps = {
    issue: KanbanIssue;
    column: ColumnRef;
    isDragging: boolean;
    otherColumns: ColumnRef[];
    onDragStart: (issueId: string) => void;
    onDragEnd: () => void;
    onRequestMove: (issue: KanbanIssue, statusId: string) => void;
    /** False for a roster Guest: the card never drags, the move menu hides. */
    canContribute: boolean;
};

/**
 * One kanban card. Memoized: during a drag, the drag/over state lives in
 * the board and re-renders it on every change of pointer target — the
 * cards themselves only re-render when their own issue or dragging flag
 * changes, keeping a 200-card board responsive.
 */
const KanbanCard = memo(function KanbanCard({
    issue,
    column,
    isDragging,
    otherColumns,
    onDragStart,
    onDragEnd,
    onRequestMove,
    canContribute,
}: KanbanCardProps) {
    const { t } = useTranslation();

    return (
        <article
            draggable={canContribute}
            data-test={`kanban-card-${issue.id}`}
            onDragStart={(e) => {
                e.dataTransfer.setData('text/plain', issue.id);
                onDragStart(issue.id);
            }}
            onDragEnd={onDragEnd}
            className={`flex ${canContribute ? 'cursor-grab' : ''} flex-col gap-2 rounded-lg border bg-card px-3 py-2.75 shadow-xs hover:border-primary/40 ${
                isDragging ? 'opacity-35' : ''
            }`}
        >
            <Link
                href={route('issues.show', issue.id)}
                className={`text-[13.5px] leading-snug font-medium hover:text-primary ${
                    column.category === 'cancelled'
                        ? 'font-normal text-muted-foreground line-through'
                        : ''
                }`}
            >
                {issue.title}
            </Link>
            <div
                className="flex min-h-5.5 flex-wrap items-center gap-2"
                onDragStart={(e) => e.stopPropagation()}
            >
                <BlockedBadge blocked={issue.blocked} unblockable={issue.unblockable} />
                <OpenChildBadge hasOpenChild={issue.hasOpenChild} statusCategory={column.category} />
                <KnowledgeBadge count={issue.knowledgePagesCount} titles={issue.knowledgePageTitles} />
                <PriorityBadge priority={issue.priority} />
                <div className="ml-auto" />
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
                {canContribute ? (
                    <DropdownMenu>
                        <DropdownMenuTrigger
                            aria-label={t('issuesPage.kanban.moveToAria', { title: issue.title })}
                            className="inline-flex h-6 cursor-pointer items-center gap-1 rounded-md px-1.5 font-mono text-[11px] text-muted-foreground outline-none hover:bg-accent hover:text-foreground"
                        >
                            <MoveRight className="size-3" />
                            {t('issuesPage.kanban.moveTo')}
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuGroup>
                                <DropdownMenuLabel>{t('issuesPage.kanban.moveTo')}</DropdownMenuLabel>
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
                ) : null}
            </div>
        </article>
    );
});

/**
 * Kanban board for a single project, embedded in the /issues kanban view.
 * Drag & drop uses the existing `issues.move` route — no optimistic updates.
 */
export function ProjectKanbanBoard({ board }: ProjectKanbanBoardProps) {
    const { t } = useTranslation();
    const [draggingId, setDraggingId] = useState<string | null>(null);
    const [overColumn, setOverColumn] = useState<string | null>(null);
    const [moveError, setMoveError] = useState<string | null>(null);
    /** A parent move waiting for the sub-tree answer. */
    const [pendingMove, setPendingMove] = useState<{ issueId: string; statusId: string; count: number } | null>(
        null,
    );

    const move = useCallback((issueId: string, statusId: string, cascade = false) => {
        setMoveError(null);
        router.post(
            route('issues.move', issueId),
            { status_id: statusId, cascade_children: cascade },
            {
                preserveState: true,
                onError: (errors) => {
                    setMoveError(errors.status_id ?? t('issuesPage.kanban.moveRefused'));
                },
                onHttpException: () => {
                    setMoveError(t('issuesPage.kanban.moveRefused'));
                    return false;
                },
            },
        );
    }, [t]);

    // Stable handlers keep the memoized cards from re-rendering on every
    // drag-state change of the board.
    const handleCardDragStart = useCallback((issueId: string) => {
        setDraggingId(issueId);
    }, []);
    const handleCardDragEnd = useCallback(() => {
        setDraggingId(null);
    }, []);
    const handleRequestMove = useCallback(
        (issue: KanbanIssue, statusId: string) => {
            const count = pendingDescendantsCount(issue.descendants, statusId);
            if (count > 0) {
                setPendingMove({ issueId: issue.id, statusId, count });
            } else {
                move(issue.id, statusId);
            }
        },
        [move],
    );

    // A parent with sub-tickets in another status asks first: the dialog
    // offers to bring the whole active sub-tree along. The server enforces
    // the rule either way — a refusal surfaces in the banner.
    const requestMove = (issue: KanbanIssue, statusId: string) => {
        handleRequestMove(issue, statusId);
    };

    const confirmMove = (cascade: boolean) => {
        const pending = pendingMove;
        setPendingMove(null);
        if (pending) move(pending.issueId, pending.statusId, cascade);
    };

    const drop = (columnId: string) => {
        setOverColumn(null);
        if (draggingId === null) return;
        const dragged = board.columns.flatMap((column) => column.issues).find((issue) => issue.id === draggingId);
        if (dragged) {
            requestMove(dragged, columnId);
        }
        setDraggingId(null);
    };

    return (
        <section className="mb-6" data-test={`project-board-${board.project.id}`}>
            <h2 className="mb-2.5 text-sm font-semibold">{board.project.name}</h2>

            {moveError ? (
                <Banner variant="danger" role="alert" icon={null} className="mb-2 px-4 py-2.5">
                    {moveError}
                </Banner>
            ) : null}

            <div className="grid grid-flow-col auto-cols-[minmax(264px,1fr)] items-start gap-3.5 overflow-x-auto pb-3">
                {board.columns.map((column) => (
                    <section
                        key={column.id}
                        data-test={`kanban-column-${board.project.id}-${column.category}`}
                        className="flex min-w-0 flex-col rounded-xl border bg-card/30"
                        onDragOver={(e) => {
                            e.preventDefault();
                            setOverColumn(column.id);
                        }}
                        onDragLeave={() => setOverColumn((current) => (current === column.id ? null : current))}
                        onDrop={(e) => {
                            e.preventDefault();
                            drop(column.id);
                        }}
                    >
                        <div className="flex flex-wrap items-center gap-2 px-3.5 pb-2.5 pt-3">
                            <strong className="text-[13px] font-semibold whitespace-nowrap">{column.name}</strong>
                            <StatusBadge name={column.category} category={column.category} />
                            <Badge
                                variant="secondary"
                                className="rounded-full bg-secondary font-mono text-[11px] text-muted-foreground"
                            >
                                {column.issuesCount}
                            </Badge>
                        </div>
                        <div
                            className={`flex min-h-24 flex-col gap-2.5 px-3.5 pb-3 pl-3.5 ${
                                overColumn === column.id && draggingId !== null
                                    ? 'rounded-b-xl outline-2 outline-dashed outline-primary/55 outline-offset-[-4px]'
                                    : ''
                            }`}
                        >
                            {column.issues.map((issue) => (
                                <KanbanCard
                                    key={issue.id}
                                    issue={issue}
                                    column={column}
                                    isDragging={draggingId === issue.id}
                                    otherColumns={board.columns.filter((candidate) => candidate.id !== column.id)}
                                    onDragStart={handleCardDragStart}
                                    onDragEnd={handleCardDragEnd}
                                    onRequestMove={handleRequestMove}
                                    canContribute={board.canContribute}
                                />
                            ))}
                            {column.issues.length === 0 ? (
                                <p className="rounded-lg border border-dashed px-2.5 py-5 text-center text-xs text-muted-foreground">
                                    {t('issuesPage.kanban.emptyColumn')}
                                </p>
                            ) : null}
                        </div>
                    </section>
                ))}
            </div>

            {pendingMove ? (
                <CascadeMoveDialog
                    count={pendingMove.count}
                    targetStatusName={
                        board.columns.find((column) => column.id === pendingMove.statusId)?.name ?? ''
                    }
                    onConfirm={confirmMove}
                    onClose={() => setPendingMove(null)}
                />
            ) : null}
        </section>
    );
}
