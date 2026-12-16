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
import { AlertTriangle, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { TrashedPage } from '../trash-types';

type TrashDeleteDialogProps = {
    /** Page being destroyed permanently, or null when the dialog is closed. */
    page: TrashedPage | null;
    onClose: () => void;
};

export function TrashDeleteDialog({ page, onClose }: TrashDeleteDialogProps) {
    const { t } = useTranslation();

    const forceDelete = () => {
        if (!page) return;
        router.delete(route('knowledge.force-delete', page.id), {
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog
            open={page !== null}
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-destructive">
                        <AlertTriangle className="size-5" aria-hidden />
                        {t('knowledge.trash.forceDeleteTitle')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('knowledge.trash.forceDeleteDescription')}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        variant="destructive"
                        data-test="confirm-force-delete-knowledge"
                        onClick={() => forceDelete()}
                    >
                        <Trash2 aria-hidden />
                        {t('knowledge.trash.forceDelete')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
