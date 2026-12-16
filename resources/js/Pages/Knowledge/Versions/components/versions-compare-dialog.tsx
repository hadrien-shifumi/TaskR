import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { VersionDiff, type DiffSide } from '@/components/version-diff';
import { useTranslation } from 'react-i18next';
import { versionOptionLabel } from '../versions-methods';
import type { VersionItem } from '../versions-types';

type VersionsCompareDialogProps = {
    open: boolean;
    versions: VersionItem[];
    fromVersionId: string | null;
    toVersionId: string | null;
    comparison: { from: DiffSide; to: DiffSide } | null;
    loadingComparison: boolean;
    onOpenChange: (open: boolean) => void;
    onSideChange: (side: 'from' | 'to', versionId: string) => void;
};

/** Compare controls and the unified diff of the two picked versions —
 *  the diff renders once both bodies arrived. */
export function VersionsCompareDialog({
    open,
    versions,
    fromVersionId,
    toVersionId,
    comparison,
    loadingComparison,
    onOpenChange,
    onSideChange,
}: VersionsCompareDialogProps) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{t('knowledge.versions.compareTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('knowledge.versions.compareDescription')}
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-3">
                    <div className="grid gap-1.5">
                        <label className="text-sm font-medium" htmlFor="compare-from-version">
                            {t('knowledge.versions.fromLabel')}
                        </label>
                        <Select value={fromVersionId ?? ''} onValueChange={(value) => {
                            if (value !== null) onSideChange('from', value);
                        }}>
                            <SelectTrigger id="compare-from-version" className="w-full">
                                <SelectValue className="min-w-0">
                                    {versions.find((version) => version.id === fromVersionId)
                                        ? versionOptionLabel(versions.find((version) => version.id === fromVersionId)!)
                                        : t('common.loading')}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                {versions.map((version) => (
                                    <SelectItem key={version.id} value={version.id}>
                                        {versionOptionLabel(version)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="grid gap-1.5">
                        <label className="text-sm font-medium" htmlFor="compare-to-version">
                            {t('knowledge.versions.toLabel')}
                        </label>
                        <Select value={toVersionId ?? ''} onValueChange={(value) => {
                            if (value !== null) onSideChange('to', value);
                        }}>
                            <SelectTrigger id="compare-to-version" className="w-full">
                                <SelectValue className="min-w-0">
                                    {versions.find((version) => version.id === toVersionId)
                                        ? versionOptionLabel(versions.find((version) => version.id === toVersionId)!)
                                        : t('common.loading')}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                {versions.map((version) => (
                                    <SelectItem key={version.id} value={version.id}>
                                        {versionOptionLabel(version)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>
                {loadingComparison ? (
                    <p className="py-8 text-center text-sm text-muted-foreground">
                        {t('common.loading')}
                    </p>
                ) : comparison ? (
                    <VersionDiff from={comparison.from} to={comparison.to} />
                ) : null}
            </DialogContent>
        </Dialog>
    );
}
