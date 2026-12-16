import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatDuration } from '@/lib/format-duration';
import { useTranslation } from 'react-i18next';
import type { NavProject } from '@/types';
import { ALL_AUTHORS } from '../project-methods';
import type { PageProps } from '../project-types';

type ProjectFiltersProps = {
    /** Managed projects offered in the project select. */
    managedProjects: NavProject[];
    project: PageProps['project'];
    members: PageProps['members'];
    authorId: number | null;
    /** Monday of the displayed week: every filter change keeps it. */
    weekStart: string;
    weekTotal: number;
    /** Navigates to a (week, project, author) URL, like the week stepper. */
    onGo: (week: string, projectId?: string, author?: number | null) => void;
};

/** The project and collaborator filters beside the week total. Both live
 *  in the URL, not in local state: each change pushes a shareable link
 *  and refetches the whole page. */
export function ProjectFilters({ managedProjects, project, members, authorId, weekStart, weekTotal, onGo }: ProjectFiltersProps) {
    const { t } = useTranslation();

    const selectAuthor = (value: string) => {
        onGo(weekStart, project.id, value === ALL_AUTHORS ? null : Number(value));
    };

    return (
        <div className="flex flex-wrap items-end justify-between gap-3">
            <div className="flex flex-wrap items-center gap-3">
                <label className="grid gap-1 text-sm">
                    <span className="text-muted-foreground">{t('myTime.projectLabel')}</span>
                    <Select value={project.id} onValueChange={(value) => value && onGo(weekStart, value)}>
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
                    <Select
                        value={authorId !== null ? String(authorId) : ALL_AUTHORS}
                        onValueChange={(value) => value !== null && selectAuthor(value)}
                    >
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
    );
}
