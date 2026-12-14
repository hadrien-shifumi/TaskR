import { BackButton } from '@/components/back-button';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageProps } from './member-activity-types';
import { MemberActivityEventsCard } from './components/member-activity-events-card';
import { MemberActivityPagination } from './components/member-activity-pagination';
import { MemberActivityWorkCard } from './components/member-activity-work-card';

/** One member's slice of the project: what they are working on right now
 *  plus their paginated journal. */
export default function MemberActivity() {
    const { project, member, assignedIssues, issuesCount, events, pagination } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.health', project.id)} />
            }
            title={<span>{project.name}</span>}
            actions={
                <>
                    <ProjectViewSwitcher projectId={project.id} active="activity" />
                    <ProjectMenu project={project} issuesCount={issuesCount} />
                </>
            }
        >
            <Head title={t('projectHealth.memberActivity.title', { name: member.name })} />

            <p className="mb-5 max-w-[62ch] text-[15px] text-muted-foreground">
                {t('projectHealth.memberActivity.intro', { member: member.name })}
            </p>

            <MemberActivityWorkCard assignedIssues={assignedIssues} />

            <MemberActivityEventsCard events={events} />

            <MemberActivityPagination projectId={project.id} memberId={member.id} pagination={pagination} />
        </AppLayout>
    );
}
