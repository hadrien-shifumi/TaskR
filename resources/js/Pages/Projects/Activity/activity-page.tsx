import { BackButton } from '@/components/back-button';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageProps } from './activity-types';
import { ActivityEventsCard } from './components/activity-events-card';
import { ActivityFilters } from './components/activity-filters';
import { ActivityPagination } from './components/activity-pagination';
import { ActivityTransitionsCard } from './components/activity-transitions-card';

export default function Activity() {
    const { project, issuesCount, events, pagination, actors, types, transitions } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.index')} />
            }
            title={<span>{project.name}</span>}
            actions={
                <>
                    <ProjectViewSwitcher projectId={project.id} active="activity" />
                    <ProjectMenu project={project} issuesCount={issuesCount} />
                </>
            }
        >
            <Head title={t('audit.headTitle', { name: project.name })} />

            <p className="mb-5 max-w-[62ch] text-[15px] text-muted-foreground">{t('audit.intro')}</p>

            <ActivityFilters projectId={project.id} actors={actors} types={types} />

            <div className="grid items-start gap-6 lg:grid-cols-[1fr_320px]">
                <div className="min-w-0">
                    <ActivityEventsCard events={events} />
                    <ActivityPagination projectId={project.id} pagination={pagination} />
                </div>

                <ActivityTransitionsCard transitions={transitions} />
            </div>
        </AppLayout>
    );
}