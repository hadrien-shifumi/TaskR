import { BackButton } from '@/components/back-button';
import { HealthBadge } from '@/components/issue-badges';
import { MilestoneHealthSection } from '@/components/milestone-health-section';
import { ProjectMenu } from '@/components/project-menu';
import { ProjectTrends } from '@/components/project-trends';
import { ProjectViewSwitcher } from '@/components/project-view-switcher';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import { isTargetPassed } from './health-methods';
import type { PageProps } from './health-types';
import { DistributionCard } from './components/health-distribution-card';
import { ExportDialog } from './components/health-export-dialog';
import { LateIssuesCard } from './components/health-late-issues-card';
import { MyWorkloadCard } from './components/health-my-workload-card';
import { ProjectionCard } from './components/health-projection-card';
import { StatCards } from './components/health-stat-cards';
import { TeamWorkloadTable } from './components/health-team-workload-table';

export default function Health() {
    const { project, health, canSeeGlobalKpis, trends, milestoneHealth, myWorkload, teamWorkload, lateIssues } =
        usePage<PageProps>().props;
    const { t } = useTranslation();

    const [exporting, setExporting] = useState(false);
    const targetPassed = isTargetPassed(project.targetDate);

    return (
        <AppLayout
            leading={
                <BackButton label={t('common.back')} fallback={route('projects.index')} />
            }
            title={
                <>
                    <span>{project.name}</span>
                    {health?.status ? <HealthBadge status={health.status} /> : null}
                </>
            }
            actions={
                <>
                    {project.targetDate !== null ? (
                        <span
                            data-test="pagebar-meta"
                            className="hidden font-mono text-xs text-muted-foreground tabular-nums sm:inline"
                        >
                            {t('home.target', { date: formatDate(project.targetDate) })}
                            {targetPassed ? t('projectBoard.overdueSuffix') : ''}
                        </span>
                    ) : null}
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="time-export"
                        onClick={() => setExporting(true)}
                    >
                        <Download aria-hidden />
                        {t('projectHealth.export.button')}
                    </Button>
                    <ProjectViewSwitcher projectId={project.id} active="health" />
                    <ProjectMenu project={project} issuesCount={health?.totalIssues ?? 0} />
                </>
            }
        >
            <Head title={t('projectHealth.headTitle', { name: project.name })} />

            <p className="mb-5 max-w-[62ch] text-[15px] text-muted-foreground">
                {project.description ? `${project.description} ` : null}
                {canSeeGlobalKpis ? null : t('projectHealth.memberIntro')}
            </p>

            {/* ── Member view: only "My workload" ── */}
            {!canSeeGlobalKpis && myWorkload ? <MyWorkloadCard workload={myWorkload} /> : null}

            {/* ── Owner/Manager view: global KPIs + team workload ── */}
            {canSeeGlobalKpis && health ? (
                <>
                    <StatCards health={health} />

                    <div className="grid items-start gap-7 lg:grid-cols-[1fr_280px]">
                        <div className="grid gap-4">
                            <DistributionCard health={health} />

                            {/* Daily trend chart (opened / closed / moved) + issues-by-type pie */}
                            {trends ? (
                                <ProjectTrends
                                    projectId={project.id}
                                    trends={trends}
                                    categories={health.issuesByCategory}
                                />
                            ) : null}

                            {/* Team workload table */}
                            {teamWorkload && teamWorkload.length > 0 ? (
                                <TeamWorkloadTable projectId={project.id} teamWorkload={teamWorkload} />
                            ) : null}

                            <LateIssuesCard
                                projectId={project.id}
                                lateIssues={lateIssues}
                                milestoneHealth={milestoneHealth}
                            />

                            <MilestoneHealthSection data={milestoneHealth} />
                        </div>

                        <ProjectionCard project={project} health={health} />
                    </div>
                </>
            ) : null}

            <ExportDialog
                open={exporting}
                onOpenChange={setExporting}
                projectId={project.id}
                projectName={project.name}
            />
        </AppLayout>
    );
}