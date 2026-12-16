import { HealthBadge } from '@/components/issue-badges';
import { Progress } from '@/components/progress';
import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import type { ProjectCard } from '../home-types';

type ProjectsHealthSectionProps = {
    projects: ProjectCard[];
};

/** Active-project health cards — one card per project with completion and
 *  target date, or the empty state when the workspace has none. */
export function ProjectsHealthSection({ projects }: ProjectsHealthSectionProps) {
    const { t } = useTranslation();

    return (
        <section className="mt-6">
            <div className="mb-3 flex items-center justify-between">
                <h2 className="text-base font-semibold">{t('home.projectsHealth')}</h2>
                <Button variant="ghost" size="sm" render={<Link href={route('projects.index')} />}>
                    {t('home.allProjects')}
                </Button>
            </div>
            {projects.length > 0 ? (
                <div className="grid gap-4 sm:grid-cols-2">
                    {projects.map((project) => (
                        <Link
                            key={project.id}
                            href={route('projects.health', project.id)}
                            className="flex flex-col gap-2.5 rounded-xl border bg-card p-4.5 transition-colors hover:border-primary/45"
                        >
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="font-semibold">{project.name}</h3>
                                <HealthBadge status={project.health.status} />
                            </div>
                            <Progress
                                value={project.health.completionPercentage ?? 0}
                                color="success"
                            />
                            <div className="flex items-center justify-between text-sm text-muted-foreground">
                                <span>{t('home.complete', { percent: project.health.completionPercentage ?? 0 })}</span>
                                <span className="font-mono text-xs tabular-nums">
                                    {project.health.targetDate
                                        ? t('home.target', { date: formatDate(project.health.targetDate) })
                                        : t('home.noTargetDate')}
                                </span>
                            </div>
                        </Link>
                    ))}
                </div>
            ) : (
                <p className="rounded-xl border border-dashed px-4 py-8 text-center text-sm text-muted-foreground">
                    {t('home.noActiveProject')}
                </p>
            )}
        </section>
    );
}
