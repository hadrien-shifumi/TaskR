import { Avatar } from '@/components/issue-badges';
import { Card, CardContent } from '@/components/ui/card';
import { useTranslation } from 'react-i18next';
import { formatHours } from '../health-methods';
import type { PersonWorkload } from '../health-types';

type MyWorkloadCardProps = {
    workload: PersonWorkload;
};

/** Member view of the health page: the single "My workload" card. */
export function MyWorkloadCard({ workload }: MyWorkloadCardProps) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-4">
            <Card className="gap-2 py-5" data-test="my-workload">
                <CardContent className="grid gap-3.5 px-5">
                    <div className="flex items-center gap-2.5">
                        <Avatar name={workload.userName} />
                        <div>
                            <h2 className="text-base font-semibold">{t('projectHealth.myWorkload')}</h2>
                            <p className="text-xs text-muted-foreground">{workload.userName}</p>
                        </div>
                    </div>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <p className="text-xs text-muted-foreground">{t('projectHealth.openIssues')}</p>
                            <p className="font-mono text-2xl font-semibold tabular-nums">
                                {workload.openIssues}
                            </p>
                        </div>
                        <div>
                            <p className="text-xs text-muted-foreground">{t('projectHealth.hoursLogged')}</p>
                            <p className="font-mono text-2xl font-semibold tabular-nums">
                                {formatHours(workload.loggedHours)}
                                <span className="text-sm text-muted-foreground">
                                    {' '}
                                    / {formatHours(workload.estimatedHours)} h
                                </span>
                            </p>
                        </div>
                        <div>
                            <p className="text-xs text-muted-foreground">{t('projectHealth.overdue')}</p>
                            <p
                                className={`font-mono text-2xl font-semibold tabular-nums ${
                                    workload.overdueIssues > 0 ? 'text-destructive' : ''
                                }`}
                            >
                                {workload.overdueIssues}
                            </p>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}