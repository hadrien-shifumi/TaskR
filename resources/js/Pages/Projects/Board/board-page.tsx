import { BackButton } from '@/components/back-button';
import { Banner } from '@/components/banner';
import { CascadeMoveDialog, pendingDescendantsCount } from '@/components/cascade-move-dialog';
import { FilterBar } from '@/components/filter-bar';
import { FlashBanner } from '@/components/flash-banner';
import { HealthBadge } from '@/components/issue-badges';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import { StartTimerConflictDialog } from '@/components/start-timer-conflict-dialog';
import { TimerProposalDialogs, useTimerControl, useTimerProposals } from '@/components/timer-widget';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { Archive, Plus } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import { completedIssueCounts, filterParamsWith, visibleIssuesCount } from './board-methods';
import type { BoardIssue, PageProps } from './board-types';
import { ArchiveCompletedDialog } from './components/board-archive-completed-dialog';
import { BoardCreateIssueDialog } from './components/board-create-issue-dialog';
import { BoardFilters } from './components/board-filters';
import { BoardGrid } from './components/board-grid';
import { boardIssueUrl, IssueDetailDialog } from './components/board-issue-detail-dialog';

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

    const completedCounts = completedIssueCounts(columns);
    const completedTotal = completedCounts.done + completedCounts.cancelled;
    const canArchiveCompleted = workspace?.role === 'owner' && completedTotal > 0;

    /** Issues currently visible — the columns carry the filtered cards. */
    const visibleCount = visibleIssuesCount(columns);

    const groupByParent = filters.group === 'parent';

    /** The partial reload keeps every other prop (project, members,
     *  labels…) behind: only the columns, the counter and the URL-derived
     *  filters refetch. */
    const boardOnly = ['columns', 'filters', 'health', 'totalUnfiltered'];

    /** Sets one URL filter (assignee, search, group); an empty value
     *  removes the param so filtered URLs stay clean and shareable. */
    const setBoardFilter = (key: string, value: string) => {
        router.get(route('projects.board', project.id), filterParamsWith(filters, key, value), {
            preserveState: true,
            only: boardOnly,
        });
    };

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

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.index')} />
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
                <BoardFilters
                    filters={filters}
                    onFilterChange={setBoardFilter}
                    projectPeople={projectPeople}
                    currentUserId={currentUserId}
                />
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

            <BoardGrid
                projectId={project.id}
                columns={columns}
                groupByParent={groupByParent}
                canContribute={Boolean(canContribute)}
                timedIssueIds={timedIssueIds}
                buildIssueHref={buildIssueHref}
                onToggleTimer={handleToggleTimer}
                onRequestMove={handleRequestMove}
                onAddIssue={(statusId) => {
                    setCreateDefaultStatusId(statusId);
                    setCreating(true);
                }}
            />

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