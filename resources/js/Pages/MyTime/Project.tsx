import { FlashBanner } from '@/components/flash-banner';
import { Banner } from '@/components/banner';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { formatDuration } from '@/lib/format-duration';
import { addDays, currentMonday } from '@/Pages/MyTime/components/week-dates';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { NavProject, PageSharedProps, TimesheetGrid, WeekTimesheet } from '@/types';
import { EntriesList } from './components/entries-list';
import { TimesheetGridTable } from './components/timesheet-grid';
import { WeekNavigator } from './components/week-navigator';

type ProjectTeamTimeProps = WeekTimesheet & {
    /** The project being read, fixed by the URL. */
    project: {
        id: string;
        name: string;
    };
    /** The filter's source: the roster plus this week's authors, by name. */
    members: {
        id: number;
        name: string;
    }[];
    /** The active collaborator filter; null = the whole team. */
    authorId: number | null;
    /** Set when the requested URL week was clamped onto the current one. */
    warning?: string | null;
};

/** Sentinel of the "everyone" choice of the collaborator filter. */
const ALL_AUTHORS = 'all';

/**
 * "Project" of the "My time" family — the manager's team view: the same
 * weekly grid covering every author of the project, with a collaborator
 * filter and a read-only entries list. Strictly read-only: no line can
 * be added, edited or deleted here, and the project, week and author all
 * live in the URL so a view can be shared.
 */
export default function Project() {
    const {
        weekStart,
        weekEnd,
        weekTotal,
        grid,
        entries,
        warning,
        project,
        members,
        authorId,
    } = usePage<ProjectTeamTimeProps>().props;
    const { navManagedProjects } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    // Issue row of the weekly grid currently filtered in the entries list.
    const [activeIssueId, setActiveIssueId] = useState<string | null>(null);

    const managedProjects: NavProject[] = navManagedProjects ?? [];

    const atCurrent = weekStart === currentMonday();
    const atOldest = weekStart === addDays(currentMonday(), -56);

    // The project, the week and the collaborator filter all ride the URL:
    // every navigation here is a shareable link, nothing lives in state.
    const go = (week: string, projectId: string = project.id, author: number | null = authorId) => {
        setActiveIssueId(null);
        router.get(
            route('my-time.project', projectId),
            {
                week,
                ...(author !== null ? { author: author } : {}),
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const selectAuthor = (value: string) => {
        go(weekStart, project.id, value === ALL_AUTHORS ? null : Number(value));
    };

    return (
        <AppLayout
            title={t('myTime.projectTitle', { project: project.name })}
            subtitle={t('myTime.projectSubtitle')}
            actions={
                <WeekNavigator weekStart={weekStart} weekEnd={weekEnd} atCurrent={atCurrent} atOldest={atOldest} onGo={(week) => go(week)} />
            }
        >
            <Head title={t('myTime.projectTitle', { project: project.name })} />

            {warning ? (
                <Banner variant="warning" data-test="clamp-warning">
                    {warning}
                </Banner>
            ) : null}

            <FlashBanner />

            <section className="grid gap-3">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-3">
                        <label className="grid gap-1 text-sm">
                            <span className="text-muted-foreground">{t('myTime.projectLabel')}</span>
                            <Select value={project.id} onValueChange={(value) => value && go(weekStart, value)}>
                                <SelectTrigger className="w-56" data-test="project-select">
                                    <SelectValue>{project.name}</SelectValue>
                                </SelectTrigger>
                                <SelectContent>
                                    {managedProjects.map((managed) => (
                                        <SelectItem key={managed.id} value={managed.id}>
                                            {managed.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </label>
                        <label className="grid gap-1 text-sm">
                            <span className="text-muted-foreground">{t('myTime.collaboratorLabel')}</span>
                            <Select value={authorId !== null ? String(authorId) : ALL_AUTHORS} onValueChange={selectAuthor}>
                                <SelectTrigger className="w-56" data-test="author-select">
                                    <SelectValue>
                                        {authorId !== null
                                            ? members.find((member) => member.id === authorId)?.name ?? t('myTime.allCollaborators')
                                            : t('myTime.allCollaborators')}
                                    </SelectValue>
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL_AUTHORS}>{t('myTime.allCollaborators')}</SelectItem>
                                    {members.map((member) => (
                                        <SelectItem key={member.id} value={String(member.id)}>
                                            {member.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </label>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {t('myTime.weekTotal')} : <span className="font-mono font-semibold tabular-nums text-foreground">{formatDuration(weekTotal)}</span>
                    </p>
                </div>

                {grid.length === 0 ? (
                    <p className="rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground" data-test="team-grid-empty">
                        {t('myTime.projectGridEmpty')}
                    </p>
                ) : (
                    <>
                        <p className="text-sm text-muted-foreground">{t('myTime.projectGridHint')}</p>
                        <TimesheetGridTable
                            weekStart={weekStart}
                            existing={grid as TimesheetGrid[]}
                            lines={[]}
                            errors={{}}
                            sentLineMap={[]}
                            activeIssueId={activeIssueId}
                            onToggleIssue={setActiveIssueId}
                            onCellChange={() => {}}
                            onNoteChange={() => {}}
                            onRemoveLine={() => {}}
                        />
                    </>
                )}

                <EntriesList entries={entries} activeIssueId={activeIssueId} onClearFilter={() => setActiveIssueId(null)} readOnly />
            </section>
        </AppLayout>
    );
}
