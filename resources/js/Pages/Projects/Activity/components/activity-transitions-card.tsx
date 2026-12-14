import { Card, CardContent } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useTranslation } from 'react-i18next';
import type { TransitionRow } from '../activity-types';

type ActivityTransitionsCardProps = {
    transitions: TransitionRow[];
};

/** Status-transition counters over the whole journal: one row per
 *  (before → after) pair, most frequent first. Aggregated server-side, so
 *  the counts stay complete on every page of the feed. */
export function ActivityTransitionsCard({ transitions }: ActivityTransitionsCardProps) {
    const { t } = useTranslation();

    return (
        <Card className="py-5" data-test="transitions-card">
            <CardContent className="grid gap-3.5 px-5">
                <h2 className="text-base font-semibold">{t('audit.transitions')}</h2>
                <p className="text-xs text-muted-foreground">{t('audit.transitionsHint')}</p>
                {transitions.length === 0 ? (
                    <p className="text-sm text-muted-foreground">{t('audit.emptyTransitions')}</p>
                ) : (
                    <Table data-test="transitions-table">
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('audit.transition')}</TableHead>
                                <TableHead className="text-right">{t('audit.count')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {transitions.map((transition) => (
                                <TableRow key={`${transition.from}-${transition.to}`}>
                                    <TableCell className="font-medium">
                                        {t('audit.fromTo', { from: transition.from, to: transition.to })}
                                    </TableCell>
                                    <TableCell className="text-right font-mono tabular-nums">
                                        {transition.count}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}