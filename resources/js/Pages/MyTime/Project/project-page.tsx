import { FlashBanner } from '@/components/flash-banner';
import { Banner } from '@/components/banner';
import { EntriesList } from '@/components/entries-list';
import { WeekNavigator } from '@/components/week-navigator';
import AppLayout from '@/layouts/app-layout';
import { addDays, currentMonday } from '@/lib/week-dates';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { NavProject, PageSharedProps } from '@/types';
import { ProjectFilters } from './components/project-filters';
import { ProjectGrid } from './components/project-grid';
import { weekQuery } from './project-methods';
import type { PageProps } from './project-types';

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
    } = usePage<PageProps>().props;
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
            weekQuery(week, author),
            { preserveState: true, preserveScroll: true },
        );
    };

    return (
        <AppLayout
            title={t('myTime.projectTitle', { project: project.name })}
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
                <ProjectFilters
                    managedProjects={managedProjects}
                    project={project}
                    members={members}
                    authorId={authorId}
                    weekStart={weekStart}
                    weekTotal={weekTotal}
                    onGo={go}
                />

                <ProjectGrid grid={grid} weekStart={weekStart} activeIssueId={activeIssueId} onToggleIssue={setActiveIssueId} />

                <EntriesList entries={entries} activeIssueId={activeIssueId} onClearFilter={() => setActiveIssueId(null)} readOnly />
            </section>
        </AppLayout>
    );
}
