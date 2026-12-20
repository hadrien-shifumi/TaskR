import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { KnowledgeExportRow } from '../index-types';

type IndexExportDeleteDialogProps = {
    /** Owned by the exports panel: the trigger sits on each row. */
    open: boolean;
    onClose: () => void;
    /** Export being deleted — only its id rides the confirmation. */
    row: KnowledgeExportRow | null;
};

/** Delete confirmation of one knowledge export (any status). */
export function IndexExportDeleteDialog({ open, onClose, row }: IndexExportDeleteDialogProps) {
    const { t } = useTranslation();

    const remove = () => {
        if (!row) return;
        router.delete(route('knowledge.export.delete', { export: row.id }), {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('knowledge.export.deleteTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('knowledge.export.deleteBody')}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant="destructive" data-test="confirm-delete-export" onClick={remove}>
                        {t('knowledge.export.confirmDelete')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
