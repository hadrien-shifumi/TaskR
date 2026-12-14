import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useTranslation } from 'react-i18next';
import type { ProjectRow } from '../index-types';
import { ProjectTableRow } from './project-table-row';

type IndexProjectsTableProps = {
    projects: ProjectRow[];
    onEdit: (project: ProjectRow) => void;
    /** Opens the archive confirmation dialog (maquette dlg-archive). */
    onArchive: (project: ProjectRow) => void;
    onDelete: (project: ProjectRow) => void;
};

/** Active projects table: computed health, completion, target date and the
 *  per-row edit / archive / delete menu. */
export function IndexProjectsTable({
    projects,
    onEdit,
    onArchive,
    onDelete,
}: IndexProjectsTableProps) {
    const { t } = useTranslation();

    return (
        <div className="overflow-hidden rounded-xl border bg-card">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead className="w-[34%]">{t('projectsPage.columnProject')}</TableHead>
                        <TableHead>{t('projectsPage.columnHealth')}</TableHead>
                        <TableHead className="w-[16%]">{t('projectsPage.columnCompleted')}</TableHead>
                        <TableHead>{t('projectsPage.columnTargetDate')}</TableHead>
                        <TableHead className="font-mono">{t('projectsPage.columnIssues')}</TableHead>
                        <TableHead className="w-10" aria-label={t('common.actions')} />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {projects.map((project) => (
                        <ProjectTableRow
                            key={project.id}
                            project={project}
                            onEdit={() => onEdit(project)}
                            onArchive={() => onArchive(project)}
                            onDelete={() => onDelete(project)}
                        />
                    ))}
                    {projects.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={6} className="py-6 text-center text-muted-foreground">
                                {t('projectsPage.empty')}
                            </TableCell>
                        </TableRow>
                    ) : null}
                </TableBody>
            </Table>
        </div>
    );
}
