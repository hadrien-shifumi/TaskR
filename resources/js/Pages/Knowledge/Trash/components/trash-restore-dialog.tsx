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
import { RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { TrashedPage } from '../trash-types';

type TrashRestoreDialogProps = {
    /** Page being restored, or null when the dialog is closed. */
    page: TrashedPage | null;
    onClose: () => void;
};

export function TrashRestoreDialog({ page, onClose }: TrashRestoreDialogProps) {
    const { t } = useTranslation();

    const restore = () => {
        if (!page) return;
        router.post(route('knowledge.restore', page.id), {}, {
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
                    <DialogTitle>{t('knowledge.trash.restoreTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('knowledge.trash.restoreDescription')}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        data-test="confirm-restore-knowledge"
                        onClick={() => restore()}
                    >
                        <RotateCcw aria-hidden />
                        {t('knowledge.trash.restore')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
