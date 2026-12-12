import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import { Avatar, AvatarStack, BlockedBadge, HealthBadge, KnowledgeBadge, OpenChildBadge, PriorityBadge, StatusBadge } from '@/components/issue-badges';
import { Banner } from '@/components/banner';
import { FilterBar } from '@/components/filter-bar';
import { FlashBanner } from '@/components/flash-banner';
import { TimerProposalDialogs, useTimerControl, useTimerProposals } from '@/components/timer-widget';
import { StartTimerConflictDialog } from '@/components/start-timer-conflict-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Archive, ArrowLeft, ChevronDown, ChevronRight, CornerLeftUp, ListTree, MoveRight, Play, Plus, Rows3, Square, User } from 'lucide-react';
import { memo, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useTranslation } from 'react-i18next';
import { CascadeMoveDialog, pendingDescendantsCount } from '@/components/cascade-move-dialog';
import type { DescendantsSummary, HealthData, LabelRef, MilestoneOption, TimerState, UserRef } from '@/types';
import type { TemplateOption } from '@/Pages/Issues/Index/types';
import { formatShortDate, formatDate } from '@/lib/format-date';
import { BoardCreateIssueDialog } from './Board/create-issue-dialog';
import { groupIntoLanes, NO_PARENT_LANE } from './Board/board-lanes';
import { ArchiveCompletedDialog } from './Board/archive-completed-dialog';
import { boardIssueUrl, IssueDetailDialog, type IssueDetailPayload } from './Board/issue-detail-dialog';

interface BoardIssue {
    id: string;
    title: string;
    priority: string;
    dueDate: string | null;
    overdue: boolean;
    blocked: boolean;
    unblockable: boolean;
    hasOpenChild: boolean;
    descendants: DescendantsSummary;
    assignees: { id: number; name: string }[];
    knowledgePagesCount: number;
    knowledgePageTitles: string[];
    parent: { id: string; title: string } | null;
    root: { id: string; title: string } | null;
    childrenProgress: { done: number; total: number };
}

interface BoardColumn {
    id: string;
    name: string;
    category: string;
    issuesCount: number;
    issues: BoardIssue[];
}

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
 * the page and re-renders it on every change of pointer target — the
 * cards themselves only re-render when their own issue or dragging flag
 * changes, keeping a busy board responsive.
 */
const BoardCard = memo(function BoardCard({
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

interface ProjectPerson {
    id: number;
    name: string;
}

type PageProps = {
    project: {
        id: string;
        name: string;
        description: string | null;
        targetDate: string | null;
    };
    health: HealthData;
    columns: BoardColumn[];
    filters: Record<string, string>;
    /** Project total before any filter — the "visible / total" counter. */
    totalUnfiltered: number;
    projectPeople: ProjectPerson[];
    currentUserId: number | null;
    /**
     * Creation-dialog data, fed by the board payload. Optional for now: the
     * matching dialog sections stay hidden until the payload ships them.
     */
    labels?: LabelRef[];
    templates?: TemplateOption[];
    members?: UserRef[];
    /** Milestones of the project, offered by the creation dialog. */
    milestones?: MilestoneOption[];
    /** Present when the URL carries an `?issue=` param: the modal is open. */
    issueDetail?: IssueDetailPayload | null;
    /** May the user write this project's content? False for a roster Guest. */
    canContribute?: boolean;
    /** Shared prop — the user's running timers in this workspace. */
    timers?: TimerState[];
    /** Shared by HandleInertiaRequests — drives the owner-only archive button. */
    workspace?: { role?: string } | null;
};

export default function Board() {
    const {
        project,
        health,
        columns,
        filters,
        totalUnfiltered,
        projectPeople,
        currentUserId,
        labels,
        templates,
        members,
        milestones,
        issueDetail,
        canContribute,
        workspace,
        timers,
    } = usePage<PageProps>().props;
    const { t } = useTranslation();
    const [draggingId, setDraggingId] = useState<string | null>(null);
    const [overColumn, setOverColumn] = useState<string | null>(null);
    const [moveError, setMoveError] = useState<string | null>(null);
    const [creating, setCreating] = useState(false);
    /** Status preselected in the creation dialog (column "+" button). */
    const [createDefaultStatusId, setCreateDefaultStatusId] = useState<string | null>(null);
    const [archivingCompleted, setArchivingCompleted] = useState(false);
    /** A parent move waiting for the sub-tree answer. */
    const [pendingMove, setPendingMove] = useState<{ issueId: string; statusId: string; count: number } | null>(
        null,
    );
    /** Proposals of timers stopped from the board, confirmed one by one. */
    const timerProposals = useTimerProposals();
    /** Card waiting for the stop-or-parallel answer before its timer starts. */
    const [startConflictIssue, setStartConflictIssue] = useState<BoardIssue | null>(null);
    const timerControl = useTimerControl({ onProposal: timerProposals.push, onError: setMoveError });
    const timedIssueIds = useMemo(() => (timers ?? []).map((timer) => timer.issueId), [timers]);

    const completedCounts = columns.reduce(
        (counts, column) => {
            if (column.category === 'done' || column.category === 'cancelled') {
                counts[column.category] += column.issues.length;
            }

            return counts;
        },
        { done: 0, cancelled: 0 },
    );
    const completedTotal = completedCounts.done + completedCounts.cancelled;
    const canArchiveCompleted = workspace?.role === 'owner' && completedTotal > 0;

    /** Issues currently visible — the columns carry the filtered cards. */
    const visibleCount = useMemo(
        () => columns.reduce((sum, column) => sum + column.issuesCount, 0),
        [columns],
    );

    /** The partial reload keeps every other prop (project, members,
     *  labels…) behind: only the columns, the counter and the URL-derived
     *  filters refetch. */
    const boardOnly = ['columns', 'filters', 'health', 'totalUnfiltered'];

    /** Sets one URL filter (assignee, search, group); an empty value
     *  removes the param so filtered URLs stay clean and shareable. */
    const setBoardFilter = (key: string, value: string) => {
        const params: Record<string, string> = { ...filters };
        if (value === '' || value === 'all' || value === 'none') {
            delete params[key];
        } else {
            params[key] = value;
        }
        router.get(route('projects.board', project.id), params, {
            preserveState: true,
            only: boardOnly,
        });
    };

    const groupByParent = filters.group === 'parent';
    const lanes = useMemo(() => (groupByParent ? groupIntoLanes(columns) : []), [groupByParent, columns]);
    const [collapsedLanes, setCollapsedLanes] = useState<string[]>([]);
    const toggleLane = (laneId: string) =>
        setCollapsedLanes((current) =>
            current.includes(laneId) ? current.filter((id) => id !== laneId) : [...current, laneId],
        );
    /** Parent card under the pointer: its children light up across columns. */
    const [hoveredParentId, setHoveredParentId] = useState<string | null>(null);

    const currentAssignee = filters.assignee ?? '';
    /** Trigger label of the assignee filter. SelectValue carries no children
     *  to fall back on — Base UI renders the raw value (the user id) by
     *  itself — so the label is resolved here from the URL filter. */
    const assigneeLabel =
        currentAssignee === ''
            ? t('projectBoard.allAssignees')
            : currentAssignee === String(currentUserId)
              ? t('projectBoard.me')
              : projectPeople.find((person) => String(person.id) === currentAssignee)?.name ??
                currentAssignee;
    const [search, setSearch] = useState(filters.q ?? '');

    // Debounced search: the query param follows the input with a beat.
    useEffect(() => {
        const timer = setTimeout(() => {
            if (search !== (filters.q ?? '')) {
                setBoardFilter('q', search);
            }
        }, 300);
        return () => clearTimeout(timer);
    }, [search]);

    /**
     * The drop is never optimistic: it calls the existing `issues.move`
     * route and the board syncs on the response. On refusal the card simply
     * never left its column — only the error surfaces. The synced reload
     * only refetches the columns and the health badge, not the shell.
     */
    const move = useCallback((issueId: string, statusId: string, cascade = false) => {
        setMoveError(null);
        router.post(
            route('issues.move', issueId),
            { status_id: statusId, cascade_children: cascade },
            {
                // `flash` rides along so the move confirmation banner shows
                // on the partial response; every other prop stays behind.
                only: ['columns', 'health', 'flash'],
                onError: (errors) => {
                    setMoveError(errors.status_id ?? t('projectBoard.moveRefused'));
                },
                onHttpException: () => {
                    setMoveError(t('projectBoard.moveRefused'));
                    return false;
                },
            },
        );
    }, [t]);

    const handleToggleTimer = useCallback(
        (issue: BoardIssue) => {
            const ownTimer = timers?.find((timer) => timer.issueId === issue.id);

            // Stopping targets this issue's timer; starting while others run
            // asks the stop-or-parallel question first — nothing is replaced
            // silently.
            if (ownTimer) {
                timerControl.stop(ownTimer.id);
                return;
            }

            if ((timers?.length ?? 0) > 0) {
                setStartConflictIssue(issue);
                return;
            }

            timerControl.start(issue.id);
        },
        [timers, timerControl.start, timerControl.stop],
    );

    // Stable handlers keep the memoized cards from re-rendering on every
    // drag-state change of the page.
    const handleCardDragStart = useCallback((issueId: string) => {
        setDraggingId(issueId);
    }, []);
    const handleCardDragEnd = useCallback(() => {
        setDraggingId(null);
    }, []);
    const handleRequestMove = useCallback(
        (issue: BoardIssue, statusId: string) => {
            const count = pendingDescendantsCount(issue.descendants, statusId);
            if (count > 0) {
                setPendingMove({ issueId: issue.id, statusId, count });
            } else {
                move(issue.id, statusId);
            }
        },
        [move],
    );
    const buildIssueHref = useCallback(
        (issueId: string) => boardIssueUrl(project.id, filters, issueId),
        [project.id, filters],
    );

    // A parent with sub-tickets in another status asks first: the dialog
    // offers to bring the whole active sub-tree along. The server enforces
    // the rule either way — a refusal surfaces in the banner.
    const confirmMove = (cascade: boolean) => {
        const pending = pendingMove;
        setPendingMove(null);
        if (pending) move(pending.issueId, pending.statusId, cascade);
    };

    const drop = (columnId: string) => {
        setOverColumn(null);
        if (draggingId === null) return;
        const dragged = columns.flatMap((column) => column.issues).find((issue) => issue.id === draggingId);
        if (dragged) {
            handleRequestMove(dragged, columnId);
        }
        setDraggingId(null);
    };

    // Columns share the board width, between 232px and 320px each; the
    // explicit min-width keeps long titles from stretching a column.
    const gridColumnsStyle = {
        gridTemplateColumns: `repeat(${columns.length}, minmax(232px, 320px))`,
        minWidth: `calc(${columns.length} * 232px + ${Math.max(columns.length - 1, 0)} * 0.875rem)`,
    };

    /** Drop target wiring; `dropKey` tells the outlined zone apart when a
     *  column is split across swimlanes. */
    const dropZoneProps = (dropKey: string, columnId: string) => ({
        onDragOver: (e: React.DragEvent) => {
            e.preventDefault();
            setOverColumn(dropKey);
        },
        onDragLeave: () => setOverColumn((current) => (current === dropKey ? null : current)),
        onDrop: (e: React.DragEvent) => {
            e.preventDefault();
            drop(columnId);
        },
    });

    const renderColumnHeader = (column: BoardColumn) => (
        <div className="flex flex-wrap items-center gap-2 px-3.5 pb-2.5 pt-3">
            <strong className="text-[13px] font-semibold whitespace-nowrap">{column.name}</strong>
            <StatusBadge name={column.category} category={column.category} />
            <Badge
                variant="secondary"
                className="rounded-full bg-secondary font-mono text-[11px] text-muted-foreground"
            >
                {column.issuesCount}
            </Badge>
            <div className="ml-auto" />
            {canContribute ? (
                <Button
                    variant="ghost"
                    size="icon"
                    data-test={`board-column-add-${column.category}`}
                    aria-label={t('projectBoard.addInColumn', { name: column.name })}
                    onClick={() => {
                        setCreateDefaultStatusId(column.id);
                        setCreating(true);
                    }}
                >
                    <Plus className="size-3.5" aria-hidden />
                </Button>
            ) : null}
        </div>
    );

    const renderCardList = (column: BoardColumn, issues: BoardIssue[], dropKey: string, sizing: string) => (
        <div
            className={`flex flex-col gap-2.5 px-3.5 pb-3 ${sizing} ${
                overColumn === dropKey && draggingId !== null
                    ? 'rounded-b-xl outline-2 outline-dashed outline-primary/55 outline-offset-[-4px]'
                    : ''
            }`}
        >
            {issues.map((issue) => (
                <BoardCard
                    key={issue.id}
                    issue={issue}
                    column={column}
                    isDragging={draggingId === issue.id}
                    otherColumns={columns.filter((candidate) => candidate.id !== column.id)}
                    timedIssueIds={timedIssueIds}
                    buildIssueHref={buildIssueHref}
                    onDragStart={handleCardDragStart}
                    onDragEnd={handleCardDragEnd}
                    onRequestMove={handleRequestMove}
                    onToggleTimer={handleToggleTimer}
                    canDrag={Boolean(canContribute)}
                    highlighted={hoveredParentId !== null && issue.parent?.id === hoveredParentId}
                    onHoverParent={setHoveredParentId}
                />
            ))}
            {issues.length === 0 && !groupByParent ? (
                <p className="rounded-lg border border-dashed px-2.5 py-5 text-center text-xs text-muted-foreground">
                    {t('projectBoard.emptyColumn')}
                </p>
            ) : null}
        </div>
    );

    return (
        <AppLayout
            leading={
                <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t('projectBoard.backToProjects')}
                    onClick={() => router.get(route('projects.index'))}
                >
                    <ArrowLeft aria-hidden />
                </Button>
            }
            title={
                <>
                    <span>{project.name}</span>
                    <HealthBadge status={health.status} />
                </>
            }
            actions={
                <>
                    <span className="hidden font-mono text-xs text-muted-foreground tabular-nums sm:inline">
                        {t('projectBoard.issuesTarget', {
                            count: health.totalIssues,
                            date: project.targetDate ? formatDate(project.targetDate) : t('home.noTargetDate'),
                        })}
                        {health.status === 'late' ? t('projectBoard.overdueSuffix') : ''}
                    </span>
                    <ProjectViewSwitcher projectId={project.id} active="board" />
                    <ProjectMenu project={project} issuesCount={health.totalIssues} />
                    {canContribute ? (
                        <Button
                            size="sm"
                            onClick={() => {
                                setCreateDefaultStatusId(null);
                                setCreating(true);
                            }}
                        >
                            <Plus className="size-3.5" aria-hidden />
                            {t('issues.newIssue')}
                        </Button>
                    ) : null}
                </>
            }
        >
            <Head title={t('projectBoard.headTitle', { name: project.name })} />

            <p className="mb-4 text-sm text-muted-foreground">
                {t('projectBoard.intro')}
            </p>

            <FlashBanner />

            <FilterBar
                search={search}
                onSearchChange={setSearch}
                searchPlaceholder={t('projectBoard.searchPlaceholder')}
                searchAriaLabel={t('projectBoard.searchAria')}
                searchClassName="w-full sm:w-56"
                visible={visibleCount}
                total={totalUnfiltered}
            >
                <Select
                    value={currentAssignee || 'all'}
                    onValueChange={(value) => setBoardFilter('assignee', value ?? '')}
                >
                    <SelectTrigger
                        className="h-7.5 w-40 text-[13px]"
                        aria-label={t('projectBoard.filterByAssignee')}
                        data-test="board-assignee-filter"
                    >
                        <User className="size-3.5 text-muted-foreground" aria-hidden />
                        <SelectValue>{assigneeLabel}</SelectValue>
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{t('projectBoard.allAssignees')}</SelectItem>
                        {currentUserId !== null ? (
                            <SelectItem value={String(currentUserId)} data-test="board-filter-me">
                                {t('projectBoard.me')}
                            </SelectItem>
                        ) : null}
                        {projectPeople
                            .filter((person) => person.id !== currentUserId)
                            .map((person) => (
                                <SelectItem key={person.id} value={String(person.id)}>
                                    <span className="flex items-center gap-2">
                                        <Avatar name={person.name} className="size-4" />
                                        {person.name}
                                    </span>
                                </SelectItem>
                            ))}
                    </SelectContent>
                </Select>
                <Select
                    value={groupByParent ? 'parent' : 'none'}
                    onValueChange={(value) => setBoardFilter('group', value ?? '')}
                >
                    <SelectTrigger
                        className="h-7.5 w-44 text-[13px]"
                        aria-label={t('projectBoard.groupBy')}
                        data-test="board-group-by"
                    >
                        <Rows3 className="size-3.5 text-muted-foreground" aria-hidden />
                        <SelectValue>
                            {groupByParent ? t('projectBoard.groupParent') : t('projectBoard.groupNone')}
                        </SelectValue>
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="none">{t('projectBoard.groupNone')}</SelectItem>
                        <SelectItem value="parent" data-test="board-group-parent">
                            {t('projectBoard.groupParent')}
                        </SelectItem>
                    </SelectContent>
                </Select>
                {canArchiveCompleted ? (
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="board-archive-completed"
                        onClick={() => setArchivingCompleted(true)}
                    >
                        <Archive className="size-3.5" aria-hidden />
                        {t('projectBoard.archiveCompleted')}
                    </Button>
                ) : null}
            </FilterBar>

            {moveError ? (
                <Banner variant="danger" role="alert" icon={null} className="mb-4 px-4 py-2.5">
                    {moveError}
                </Banner>
            ) : null}

            <div className="flex min-h-[calc(100dvh-15rem)] flex-col overflow-x-auto pb-3">
                {groupByParent ? (
                    <div className="grid w-full flex-1 content-start gap-3.5" data-test="board-lanes">
                        <div className="grid items-start gap-3.5" style={gridColumnsStyle}>
                            {columns.map((column) => (
                                <section
                                    key={column.id}
                                    data-test={`board-column-${column.category}`}
                                    className="flex min-w-0 flex-col rounded-xl border bg-card/30"
                                >
                                    {renderColumnHeader(column)}
                                </section>
                            ))}
                        </div>
                        {lanes.map((lane) => {
                            const collapsed = collapsedLanes.includes(lane.id);

                            return (
                                <section key={lane.id} data-test={`board-lane-${lane.id}`} className="grid gap-2">
                                    <button
                                        type="button"
                                        onClick={() => toggleLane(lane.id)}
                                        aria-expanded={!collapsed}
                                        className="flex w-fit cursor-pointer items-center gap-1.5 rounded-md px-1 text-[13px] font-semibold hover:text-primary"
                                    >
                                        {collapsed ? (
                                            <ChevronRight className="size-3.5" aria-hidden />
                                        ) : (
                                            <ChevronDown className="size-3.5" aria-hidden />
                                        )}
                                        {lane.id === NO_PARENT_LANE ? t('projectBoard.noParentLane') : lane.title}
                                        <Badge
                                            variant="secondary"
                                            className="rounded-full bg-secondary font-mono text-[11px] font-normal text-muted-foreground"
                                        >
                                            {lane.count}
                                        </Badge>
                                    </button>
                                    {collapsed ? null : (
                                        <div className="grid items-start gap-3.5" style={gridColumnsStyle}>
                                            {columns.map((column) => (
                                                <div
                                                    key={column.id}
                                                    data-test={`board-lane-cell-${lane.id}-${column.category}`}
                                                    className="min-w-0 rounded-xl border border-dashed bg-card/20"
                                                    {...dropZoneProps(`${lane.id}:${column.id}`, column.id)}
                                                >
                                                    {renderCardList(
                                                        column,
                                                        lane.issuesByColumn[column.id] ?? [],
                                                        `${lane.id}:${column.id}`,
                                                        'min-h-14 pt-3',
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </section>
                            );
                        })}
                        {lanes.length === 0 ? (
                            <p className="rounded-lg border border-dashed px-2.5 py-5 text-center text-xs text-muted-foreground">
                                {t('projectBoard.noLanes')}
                            </p>
                        ) : null}
                    </div>
                ) : (
                    <div className="grid w-full flex-1 items-stretch gap-3.5" style={gridColumnsStyle}>
                        {columns.map((column) => (
                            <section
                                key={column.id}
                                data-test={`board-column-${column.category}`}
                                className="flex min-w-0 flex-col rounded-xl border bg-card/30"
                                {...dropZoneProps(column.id, column.id)}
                            >
                                {renderColumnHeader(column)}
                                {renderCardList(column, column.issues, column.id, 'min-h-24 flex-1')}
                            </section>
                        ))}
                    </div>
                )}
            </div>

            <BoardCreateIssueDialog
                key={createDefaultStatusId ?? 'new'}
                open={creating}
                onClose={() => setCreating(false)}
                project={{ id: project.id, name: project.name }}
                statuses={columns.map((column) => ({
                    id: column.id,
                    name: column.name,
                    category: column.category,
                }))}
                labels={labels ?? []}
                templates={templates ?? []}
                members={members ?? []}
                milestones={milestones ?? []}
                defaultStatusId={createDefaultStatusId}
            />
            <ArchiveCompletedDialog
                projectId={project.id}
                open={archivingCompleted}
                doneCount={completedCounts.done}
                cancelledCount={completedCounts.cancelled}
                onClose={() => setArchivingCompleted(false)}
            />

            {pendingMove ? (
                <CascadeMoveDialog
                    count={pendingMove.count}
                    targetStatusName={columns.find((column) => column.id === pendingMove.statusId)?.name ?? ''}
                    onConfirm={confirmMove}
                    onClose={() => setPendingMove(null)}
                />
            ) : null}

            {issueDetail ? (
                <IssueDetailDialog
                    projectId={project.id}
                    filters={filters}
                    detail={issueDetail}
                />
            ) : null}

            {startConflictIssue ? (
                <StartTimerConflictDialog
                    runningTimers={timers ?? []}
                    onStopOthers={() => {
                        const target = startConflictIssue;
                        setStartConflictIssue(null);
                        timerControl.start(target.id, { stopPrevious: true });
                    }}
                    onParallel={() => {
                        const target = startConflictIssue;
                        setStartConflictIssue(null);
                        timerControl.start(target.id);
                    }}
                    onClose={() => setStartConflictIssue(null)}
                />
            ) : null}

            <TimerProposalDialogs proposals={timerProposals.proposals} onConsumed={timerProposals.consumeOne} />
        </AppLayout>
    );
}
