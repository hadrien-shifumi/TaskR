import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { downloadExport } from '@/lib/download-export';
import { currentMonthBounds } from '../health-methods';

type ExportDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    projectId: string;
    projectName: string;
};

/** Time entries export: format plus a bounded period, defaulting to the
 *  current month. The export is open to every reader of the page — the
 *  server enforces each account's perimeter. */
export function ExportDialog({ open, onOpenChange, projectId, projectName }: ExportDialogProps) {
    const { t } = useTranslation();
    const [exportError, setExportError] = useState<string | null>(null);
    const [timeExport, setTimeExport] = useState(() => ({ format: 'csv', ...currentMonthBounds() }));

    const exportTimeEntries = async (event: React.FormEvent) => {
        event.preventDefault();
        setExportError(null);

        const result = await downloadExport(
            route('time-entries.export'),
            {
                project: projectId,
                worked_after: timeExport.after,
                worked_before: timeExport.before,
                format: timeExport.format,
            },
            t('projectHealth.export.failed'),
        );

        if (result.ok) {
            onOpenChange(false);
        } else {
            setExportError(result.error);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('projectHealth.export.title')}</DialogTitle>
                    <DialogDescription>
                        {t('projectHealth.export.description', { name: projectName })}
                    </DialogDescription>
                </DialogHeader>
                <form className="grid gap-4" onSubmit={exportTimeEntries}>
                    <div className="grid gap-2">
                        <Label htmlFor="time-export-format">{t('projectHealth.export.format')}</Label>
                        <Select
                            value={timeExport.format}
                            onValueChange={(value) =>
                                value && setTimeExport((state) => ({ ...state, format: value }))
                            }
                        >
                            <SelectTrigger id="time-export-format" data-test="time-export-format" className="w-full">
                                <SelectValue>
                                    {timeExport.format === 'json'
                                        ? t('projectHealth.export.json')
                                        : t('projectHealth.export.csv')}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="csv">{t('projectHealth.export.csv')}</SelectItem>
                                <SelectItem value="json">{t('projectHealth.export.json')}</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <label className="grid gap-1.5 text-sm" htmlFor="time-export-after">
                            <span className="text-muted-foreground">
                                {t('projectHealth.export.workedAfter')}
                            </span>
                            <Input
                                id="time-export-after"
                                type="date"
                                data-test="time-export-after"
                                value={timeExport.after}
                                onChange={(event) =>
                                    setTimeExport((state) => ({ ...state, after: event.target.value }))
                                }
                            />
                        </label>
                        <label className="grid gap-1.5 text-sm" htmlFor="time-export-before">
                            <span className="text-muted-foreground">
                                {t('projectHealth.export.workedBefore')}
                            </span>
                            <Input
                                id="time-export-before"
                                type="date"
                                data-test="time-export-before"
                                value={timeExport.before}
                                onChange={(event) =>
                                    setTimeExport((state) => ({ ...state, before: event.target.value }))
                                }
                            />
                        </label>
                    </div>
                    {exportError ? (
                        <p role="alert" data-test="export-error" className="text-sm text-destructive">
                            {exportError}
                        </p>
                    ) : null}
                    <DialogFooter>
                        <Button type="submit" data-test="time-export-submit">
                            <Download aria-hidden />
                            {t('projectHealth.export.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}