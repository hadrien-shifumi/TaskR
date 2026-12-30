import { StatusBadge } from '@/components/issue-badges';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ChevronDown, ChevronRight, Plus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { boardGridStyle, groupIntoLanes, NO_PARENT_LANE } from '../board-methods';
import type { BoardColumn, BoardIssue } from '../board-types';
import { BoardCard } from './board-card';

/** localStorage key of a project's expanded swimlanes. The board remounts on
 *  every Inertia page, so the reader's expand/collapse choices live here
 *  rather than in component state alone. */
const boardLanesStorageKey = (projectId: string) => `board-lanes-expanded-${projectId}`;

/** Reads the persisted expanded swimlane ids of a project; a corrupt or
 *  unavailable store simply yields the collapsed default. */
function readExpandedLanes(projectId: string): string[] {
    try {
        const raw = localStorage.getItem(boardLanesStorageKey(projectId));
        const parsed: unknown = raw === null ? [] : JSON.parse(raw);

        return Array.isArray(parsed) ? parsed.filter((id): id is string => typeof id === 'string') : [];
    } catch {
        return [];
    }
}

function writeExpandedLanes(projectId: string, laneIds: string[]): void {
    try {
        localStorage.setItem(boardLanesStorageKey(projectId), JSON.stringify(laneIds));
    } catch {
        // Storage unavailable: the toggle still works for this session.
    }
}

type BoardGridProps = {
    /** Project id — scopes the swimlane expand/collapse state in localStorage. */
    projectId: string;
    columns: BoardColumn[];
    /** Swimlanes group the columns by top-level parent. */
    groupByParent: boolean;
    /** False for a project Guest: cards never leave their column. */
    canContribute: boolean;
    /** Issues currently timed by the user — one timer may run per issue. */
    timedIssueIds: string[];
    buildIssueHref: (issueId: string) => string;
    onToggleTimer: (issue: BoardIssue) => void;
    onRequestMove: (issue: BoardIssue, statusId: string) => void;
    /** Column "+" button: opens the creation dialog preseeded with the status. */
    onAddIssue: (statusId: string) => void;
};

/**
 * The board grid: status columns holding the issue cards, drag-and-drop
 * between columns, and the optional "by parent" swimlanes. Owns the whole
 * drag/over/hover/collapse state — the page only receives the resolved
 * move requests (cascade checks and dialogs live there).
 */
export function BoardGrid({
    projectId,
    columns,
    groupByParent,
    canContribute,
    timedIssueIds,
    buildIssueHref,
    onToggleTimer,
    onRequestMove,
    onAddIssue,
}: BoardGridProps) {
    const { t } = useTranslation();
    const [draggingId, setDraggingId] = useState<string | null>(null);
    const [overColumn, setOverColumn] = useState<string | null>(null);
    /** Parent card under the pointer: its children light up across columns. */
    const [hoveredParentId, setHoveredParentId] = useState<string | null>(null);
    /** Swimlanes start collapsed; the reader's expansions persist per project
     *  in localStorage, so a reload restores the last view. */
    const [expandedLanes, setExpandedLanes] = useState<string[]>(() => readExpandedLanes(projectId));

    const lanes = useMemo(() => (groupByParent ? groupIntoLanes(columns) : []), [groupByParent, columns]);
    const toggleLane = (laneId: string) => {
        const next = expandedLanes.includes(laneId)
            ? expandedLanes.filter((id) => id !== laneId)
            : [...expandedLanes, laneId];
        setExpandedLanes(next);
        writeExpandedLanes(projectId, next);
    };

    // Stable handlers keep the memoized cards from re-rendering on every
    // drag-state change of the grid.
    const handleCardDragStart = useCallback((issueId: string) => {
        setDraggingId(issueId);
    }, []);
    const handleCardDragEnd = useCallback(() => {
        setDraggingId(null);
    }, []);

    /**
     * The drop is never optimistic: it reports the resolved issue to the
     * page, which calls the existing `issues.move` route and the board
     * syncs on the response. On refusal the card simply never left its
     * column — only the error surfaces.
     */
    const drop = (columnId: string) => {
        setOverColumn(null);
        if (draggingId === null) return;
        const dragged = columns.flatMap((column) => column.issues).find((issue) => issue.id === draggingId);
        if (dragged) {
            onRequestMove(dragged, columnId);
        }
        setDraggingId(null);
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
                    onClick={() => onAddIssue(column.id)}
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
                    onRequestMove={onRequestMove}
                    onToggleTimer={onToggleTimer}
                    canDrag={canContribute}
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
        <div className="flex min-h-[calc(100dvh-15rem)] flex-col overflow-x-auto pb-3">
            {groupByParent ? (
                <div className="grid w-full flex-1 content-start gap-3.5" data-test="board-lanes">
                    <div className="grid items-start gap-3.5" style={boardGridStyle(columns.length)}>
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
                        const collapsed = !expandedLanes.includes(lane.id);

                        return (
                            <section key={lane.id} data-test={`board-lane-${lane.id}`} className="grid gap-2">
                                <button
                                    type="button"
                                    onClick={() => toggleLane(lane.id)}
                                    aria-expanded={!collapsed}
                                    data-test={`board-lane-toggle-${lane.id}`}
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
                                    <div className="grid items-start gap-3.5" style={boardGridStyle(columns.length)}>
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
                <div className="grid w-full flex-1 items-stretch gap-3.5" style={boardGridStyle(columns.length)}>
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
    );
}