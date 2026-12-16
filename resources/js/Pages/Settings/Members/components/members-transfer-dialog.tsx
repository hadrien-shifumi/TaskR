import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import type { MemberRow } from '../members-types';

type MembersTransferDialogProps = {
    member: MemberRow | null;
    onClose: () => void;
};

/** Ownership transfer dialog: owns its field-less form and posts the
 *  transfer for the member handed over by the row action menu. */
export function MembersTransferDialog({ member, onClose }: MembersTransferDialogProps) {
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    const transferForm = useForm<Record<string, never>>({});

    const submitTransfer = (e: React.FormEvent) => {
        e.preventDefault();
        if (!member) return;
        transferForm.post(route('workspaces.members.transfer-ownership', [workspace?.id, member.id]), {
            onSuccess: () => onClose(),
        });
    };

    return (
        <Dialog open={member !== null} onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('membersPage.transferTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('membersPage.transferDescription', { name: member?.name ?? '' })}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submitTransfer} className="grid gap-4">
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={transferForm.processing}
                            onClick={() => onClose()}
                        >
                            {t('membersPage.transferCancel')}
                        </Button>
                        <Button type="submit" disabled={transferForm.processing}>
                            {t('membersPage.transferConfirm')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
