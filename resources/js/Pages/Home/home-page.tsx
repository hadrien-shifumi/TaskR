import { QuickCreateIssueDialog } from '@/components/quick-create-issue-dialog';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { MyIssuesSection } from './components/home-my-issues';
import { ProjectsHealthSection } from './components/home-projects-health';
import { StatCards } from './components/home-stat-cards';
import { toProjectOptions } from './home-methods';
import type { PageProps } from './home-types';

/** Workspace home: headline stats, project health cards and the assigned
 *  issues panel, with the quick-create issue dialog on the pagebar. */
export default function Home() {
    const { appName, stats, projects, myIssues } = usePage<PageProps>().props;
    const { t } = useTranslation();
    const [creating, setCreating] = useState(false);

    return (
        <AppLayout
            title={t('home.title')}
            actions={
                projects.length > 0 ? (
                    <Button size="sm" variant="outline" onClick={() => setCreating(true)}>
                        <Plus />
                        {t('home.newIssue')}
                    </Button>
                ) : null
            }
        >
            <Head title={t('home.title')} />

            <StatCards stats={stats} />

            <ProjectsHealthSection projects={projects} />

            <MyIssuesSection myIssues={myIssues} />

            <QuickCreateIssueDialog
                open={creating}
                onClose={() => setCreating(false)}
                projects={toProjectOptions(projects)}
            />
        </AppLayout>
    );
}
