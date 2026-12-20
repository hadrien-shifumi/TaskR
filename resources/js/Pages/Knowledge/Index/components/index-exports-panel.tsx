import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Download, FileDown, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { downloadExport } from '@/lib/download-export';
import { formatRelativeDate } from '@/lib/format-date';
import { formatBytes, isExportActive } from '../index-methods';
import type { KnowledgeExportRow } from '../index-types';
import { IndexExportDeleteDialog } from './index-export-delete-dialog';

type IndexExportsPanelProps = {
    /** Presenter rows of the filtered project — most recent first. */
    exports: KnowledgeExportRow[];
};

/** Badge look of each export status; the label itself is translated. */
const STATUS_VARIANTS = {
    pending: 'secondary',
    rendering: 'default',
    ready: 'outline',
    failed: 'destructive',
} as const;

/**
 * The PDF exports of the filtered project: one row per request — status
 * badge, section progress, request date, stored file size, refusal message
 * — with the download and delete actions. While at least one export still
 * moves, the panel polls the `exports` prop every 3 seconds, leaving the
 * rest of the page behind; the interval dies with the last active row.
 */
export function IndexExportsPanel({ exports }: IndexExportsPanelProps) {
    const { t } = useTranslation();
    const [deleting, setDeleting] = useState<KnowledgeExportRow | null>(null);

    const activeCount = exports.filter(isExportActive).length;

    // Polling only while the work is not settled: the dependency is the
    // active count, so the interval is armed and disarmed by the data
    // itself — a reload that flips the last row to ready clears it.
    useEffect(() => {
        if (activeCount === 0) return undefined;

        const interval = setInterval(() => {
            // `reload` always preserves scroll and state: only the exports
            // prop refetches, the rest of the shell stays behind.
            router.reload({ only: ['exports'] });
        }, 3000);

        return () => clearInterval(interval);
    }, [activeCount]);

    /** Hands the stored PDF to the browser through the blob helper. */
    const download = async (row: KnowledgeExportRow) => {
        if (!row.downloadUrl) return;
        await downloadExport(row.downloadUrl, {}, t('knowledge.export.downloadError'));
    };

    return (
        <Card className="mb-6" data-test="knowledge-exports-panel">
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <FileDown aria-hidden />
                    {t('knowledge.export.title')}
                </CardTitle>
            </CardHeader>
            <CardContent className="px-3 pb-3 pt-0">
                {exports.length === 0 ? (
                    <p className="px-3 py-2.5 text-sm text-muted-foreground">
                        {t('knowledge.export.empty')}
                    </p>
                ) : (
                    <ul className="divide-y">
                        {exports.map((row) => (
                            <li
                                key={row.id}
                                data-test="knowledge-export-row"
                                className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2.5"
                            >
                                <Badge variant={STATUS_VARIANTS[row.status]}>
                                    {t(`knowledge.export.status.${row.status}`)}
                                </Badge>

                                {isExportActive(row) ? (
                                    <div
                                        data-test="knowledge-export-progress"
                                        className="flex min-w-40 flex-1 items-center gap-2"
                                    >
                                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-muted">
                                            <div
                                                className="h-full bg-primary transition-all"
                                                style={{
                                                    width: `${row.sectionsTotal > 0 ? Math.round((row.sectionsDone / row.sectionsTotal) * 100) : 0}%`,
                                                }}
                                            />
                                        </div>
                                        <span className="text-xs text-muted-foreground">
                                            {t('knowledge.export.progress', {
                                                done: row.sectionsDone,
                                                total: row.sectionsTotal,
                                            })}
                                        </span>
                                    </div>
                                ) : null}

                                <span className="text-xs text-muted-foreground">
                                    {t('knowledge.export.requestedAt', {
                                        date: formatRelativeDate(row.requestedAt),
                                    })}
                                </span>

                                {row.fileSize !== null ? (
                                    <span className="text-xs text-muted-foreground">
                                        {formatBytes(row.fileSize)}
                                    </span>
                                ) : null}

                                {row.error ? (
                                    <span className="w-full text-xs text-destructive">
                                        {row.error}
                                    </span>
                                ) : null}

                                <div className="ml-auto flex items-center gap-1.5">
                                    {row.downloadUrl ? (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => void download(row)}
                                            data-test="knowledge-export-download"
                                        >
                                            <Download aria-hidden />
                                            {t('knowledge.export.download')}
                                        </Button>
                                    ) : null}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => setDeleting(row)}
                                        data-test="knowledge-export-delete"
                                    >
                                        <Trash2 aria-hidden />
                                        {t('knowledge.export.delete')}
                                    </Button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
            <IndexExportDeleteDialog
                open={deleting !== null}
                onClose={() => setDeleting(null)}
                row={deleting}
            />
        </Card>
    );
}
