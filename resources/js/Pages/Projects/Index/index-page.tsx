import { FlashBanner } from '@/components/flash-banner';
import { Button } from '@/components/ui/button';
import { DeleteProjectDialog } from '@/components/delete-project-dialog';
import { ProjectFormDialog } from '@/components/project-form-dialog';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { Archive } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ArchiveProjectDialog } from './components/archive-project-dialog';
import { ArchivedProjectsDialog } from './components/archived-projects-dialog';
import { IndexProjectsTable } from './components/index-projects-table';
import type { PageProps, ProjectRow } from './index-types';

/** Workspace projects: the active table plus the archived dialog reachable
 *  from the pagebar. */
export default function Index() {
    const { projects } = usePage<PageProps>().props;
    const { t } = useTranslation();
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<ProjectRow | null>(null);
    const [archiving, setArchiving] = useState<ProjectRow | null>(null);
    const [deleting, setDeleting] = useState<ProjectRow | null>(null);
    const [showArchived, setShowArchived] = useState(false);

    return (
        <AppLayout
            title={t('projectsPage.title')}
            subtitle={t('projectsPage.subtitle')}
            actions={
                <>
                    {projects.archived.length > 0 ? (
                        <Button
                            variant="outline"
                            size="sm"
                            data-test="open-archived-dialog"
                            onClick={() => setShowArchived(true)}
                        >
                            <Archive className="size-3.5" aria-hidden />
                            {t('projectsPage.archived')}
                            <span className="font-mono opacity-70">{projects.archived.length}</span>
                        </Button>
                    ) : null}
                    <Button size="sm" onClick={() => setCreating(true)}>
                        {t('projectsPage.newProject')}
                    </Button>
                </>
            }
        >
            <Head title={t('projectsPage.title')} />

            <FlashBanner />

            <p className="mb-4 text-sm text-muted-foreground">
                {t('projectsPage.intro')}
            </p>

            <IndexProjectsTable
                projects={projects.active}
                onEdit={setEditing}
                onArchive={setArchiving}
                onDelete={setDeleting}
            />

            <ArchivedProjectsDialog
                open={showArchived}
                projects={projects.archived}
                onClose={() => setShowArchived(false)}
            />

            <ProjectFormDialog
                open={creating || editing !== null}
                project={editing}
                onClose={() => {
                    setCreating(false);
                    setEditing(null);
                }}
            />

            <ArchiveProjectDialog project={archiving} onClose={() => setArchiving(null)} />

            <DeleteProjectDialog project={deleting} onClose={() => setDeleting(null)} />
        </AppLayout>
    );
}
