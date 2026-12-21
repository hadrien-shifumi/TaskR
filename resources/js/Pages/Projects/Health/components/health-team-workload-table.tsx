import { Avatar } from '@/components/issue-badges';
import { Card, CardContent } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { formatHours } from '../health-methods';
import type { PersonWorkload } from '../health-types';
import { TeamWorkloadChart } from './health-team-workload-chart';

type TeamWorkloadTableProps = {
    projectId: string;
    teamWorkload: PersonWorkload[];
};

/** Owner/Manager view: per-member workload, each name linking to the
 *  member activity page. */
export function TeamWorkloadTable({ projectId, teamWorkload }: TeamWorkloadTableProps) {
    const { t } = useTranslation();

    return (
        <Card className="py-5" data-test="team-workload">
            <CardContent className="grid gap-3.5 px-5">
                <h2 className="text-base font-semibold">{t('projectHealth.teamWorkload')}</h2>
                <TeamWorkloadChart teamWorkload={teamWorkload} />
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('projectHealth.member')}</TableHead>
                            <TableHead className="text-right">{t('projectHealth.openIssues')}</TableHead>
                            <TableHead className="text-right">{t('projectHealth.hours')}</TableHead>
                            <TableHead className="text-right">{t('projectHealth.overdue')}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {teamWorkload.map((person) => (
                            <TableRow key={person.userId}>
                                <TableCell>
                                    <Link
                                        href={route('projects.memberActivity', { project: projectId, member: String(person.userId) })}
                                        className="flex items-center gap-2.5 rounded-md hover:bg-muted/60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        data-test="team-member-activity-link"
                                    >
                                        <Avatar name={person.userName} />
                                        <span className="font-medium">{person.userName}</span>
                                    </Link>
                                </TableCell>
                                <TableCell className="text-right font-mono tabular-nums">
                                    {person.openIssues}
                                </TableCell>
                                <TableCell className="text-right font-mono tabular-nums">
                                    {formatHours(person.loggedHours)} / {formatHours(person.estimatedHours)} h
                                </TableCell>
                                <TableCell
                                    className={`text-right font-mono tabular-nums ${
                                        person.overdueIssues > 0 ? 'text-destructive' : ''
                                    }`}
                                >
                                    {person.overdueIssues}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </CardContent>
        </Card>
    );
}