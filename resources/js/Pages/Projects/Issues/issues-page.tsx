import { BackButton } from '@/components/back-button';
import { FlashBanner } from '@/components/flash-banner';
import { HealthBadge } from '@/components/issue-badges';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { hasActiveFilters, lastPageOf } from './issues-methods';
import type { PageProps } from './issues-types';
import { IssuesCardList } from './components/issues-card-list';
import { IssuesEmptyState } from './components/issues-empty-state';
import { IssuesFilterBar } from './components/issues-filter-bar';
import { IssuesPagination } from './components/issues-pagination';
import { IssuesTable } from './components/issues-table';

/** Tickets list of one project: the same paginated engine as the
 *  workspace issues page, scoped to the project, with the shared
 *  title / identifier search. The filters live in the URL. */
export default function Issues() {
    const {
        project,
        health,
        issues,
        total,
        totalUnfiltered,
        page,
        perPage,
        filters,
    } = usePage<PageProps>().props;
    const { t } = useTranslation();
    const lastPage = lastPageOf(total, perPage);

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
                    <ProjectViewSwitcher projectId={project.id} active="issues" />
                    <ProjectMenu project={project} issuesCount={totalUnfiltered} />
                </>
            }
        >
            <Head title={t('projectIssues.headTitle', { name: project.name })} />

            <FlashBanner />

            <IssuesFilterBar
                projectId={project.id}
                filters={filters}
                visible={issues.length}
                total={totalUnfiltered}
            />

            {issues.length === 0 ? (
                <IssuesEmptyState hasActiveFilters={hasActiveFilters(filters)} />
            ) : (
                <>
                    <IssuesCardList issues={issues} />
                    <IssuesTable issues={issues} />
                </>
            )}

            <IssuesPagination
                projectId={project.id}
                filters={filters}
                page={page}
                lastPage={lastPage}
                total={total}
            />

            <p className="mt-3 text-[13px] text-muted-foreground">
                {t('issuesPage.ulidNote')}
            </p>
        </AppLayout>
    );
}
