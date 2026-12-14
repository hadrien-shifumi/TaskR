import { BackButton } from '@/components/back-button';
import { FlashBanner } from '@/components/flash-banner';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { hasActiveFilters } from './archives-methods';
import type { PageProps } from './archives-types';
import { ArchivesEmptyState } from './components/archives-empty-state';
import { ArchivesFilterBar } from './components/archives-filter-bar';
import { ArchivesIssuesTable } from './components/archives-issues-table';
import { ArchivesPagination } from './components/archives-pagination';

/** The archive of a project: read-only history, unarchiving is reserved
 * to the workspace owner (the toggle cascades back to the subtree). */
export default function Archives() {
    const { project, issues, pagination, filters, statuses, members, canUnarchive } =
        usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.board', project.id)} />
            }
            title={<span>{t('projectArchives.title', { name: project.name })}</span>}
            actions={
                <>
                    <ProjectViewSwitcher projectId={project.id} active="board" />
                    <ProjectMenu project={project} issuesCount={0} />
                </>
            }
        >
            <Head title={t('projectArchives.headTitle', { name: project.name })} />

            <p className="mb-4 text-sm text-muted-foreground">{t('projectArchives.intro')}</p>

            <FlashBanner />

            <ArchivesFilterBar
                projectId={project.id}
                filters={filters}
                statuses={statuses}
                members={members}
                total={pagination.total}
            />

            {issues.length === 0 ? (
                <ArchivesEmptyState hasActiveFilters={hasActiveFilters(filters)} />
            ) : (
                <ArchivesIssuesTable issues={issues} canUnarchive={canUnarchive} />
            )}

            <ArchivesPagination projectId={project.id} pagination={pagination} filters={filters} />
        </AppLayout>
    );
}