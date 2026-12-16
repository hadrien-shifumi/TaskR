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
import type { SelectedPage } from '../index-types';

type IndexDeleteDialogProps = {
    /** Owned by the page: the trigger sits in the reader header. */
    open: boolean;
    onClose: () => void;
    /** Page being deleted — only its title rides the confirmation. */
    selected: SelectedPage | null;
};

/** Delete confirmation of the open knowledge page. */
export function IndexDeleteDialog({ open, onClose, selected }: IndexDeleteDialogProps) {
    const { t } = useTranslation();

    const remove = () => {
        if (!selected) return;
        router.delete(route('knowledge.destroy', selected.id), {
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
                    <DialogTitle>{t('knowledge.deleteTitle', { title: selected?.title })}</DialogTitle>
                    <DialogDescription>
                        {t('knowledge.deleteDescription')}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant="destructive" data-test="confirm-delete-knowledge" onClick={remove}>
                        {t('common.delete')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
