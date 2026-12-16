import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { TableCell, TableRow } from '@/components/ui/table';
import { RotateCcw, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { formatDate } from '@/lib/format-date';
import { daysBeforePurge } from '../trash-methods';
import type { TrashedPage } from '../trash-types';

type TrashTableRowProps = {
    page: TrashedPage;
    /** Opens the restore confirmation dialog. */
    onRestore: (page: TrashedPage) => void;
    /** Opens the force-delete confirmation dialog. */
    onForceDelete: (page: TrashedPage) => void;
};

export function TrashTableRow({ page, onRestore, onForceDelete }: TrashTableRowProps) {
    const { t } = useTranslation();
    const days = daysBeforePurge(page.deletedAt);

    const reasonBadge = (reason: string | null) => {
        if (reason === 'cascade_project') {
            return <Badge variant="secondary">{t('knowledge.trash.reasonCascade')}</Badge>;
        }
        return <Badge variant="outline">{t('knowledge.trash.reasonManual')}</Badge>;
    };

    return (
        <TableRow>
            <TableCell className="font-medium">{page.title}</TableCell>
            <TableCell>
                {page.projectName ?? (
                    <span className="text-muted-foreground">
                        {t('knowledge.trash.transverse')}
                    </span>
                )}
            </TableCell>
            <TableCell>{page.deletedBy ?? '—'}</TableCell>
            <TableCell className="tabular-nums">
                {formatDate(page.deletedAt)}
            </TableCell>
            <TableCell>
                {days > 0 ? (
                    <span
                        className="text-sm tabular-nums"
                        data-test={`trash-purge-${page.id}`}
                    >
                        {days > 1
                            ? t('knowledge.trash.purgeInPlural', { count: days })
                            : t('knowledge.trash.purgeIn', { count: days })}
                    </span>
                ) : (
                    <Badge variant="destructive" data-test={`trash-purge-${page.id}`}>
                        {t('knowledge.trash.purgeImminent')}
                    </Badge>
                )}
            </TableCell>
            <TableCell>{reasonBadge(page.deletedReason)}</TableCell>
            <TableCell>
                <div className="flex justify-end gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        data-test={`trash-restore-${page.id}`}
                        onClick={() => onRestore(page)}
                    >
                        <RotateCcw aria-hidden />
                        {t('knowledge.trash.restore')}
                    </Button>
                    <Button
                        variant="destructive"
                        size="sm"
                        data-test={`trash-force-delete-${page.id}`}
                        onClick={() => onForceDelete(page)}
                    >
                        <Trash2 aria-hidden />
                        {t('knowledge.trash.forceDelete')}
                    </Button>
                </div>
            </TableCell>
        </TableRow>
    );
}
