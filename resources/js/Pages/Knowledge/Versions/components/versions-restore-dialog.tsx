import { router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { VersionItem } from '../versions-types';

type VersionsRestoreDialogProps = {
    version: VersionItem | null;
    pageId: string;
    onDismiss: () => void;
};

/** Confirmation dialog restoring a version as the page's current body. */
export function VersionsRestoreDialog({ version, pageId, onDismiss }: VersionsRestoreDialogProps) {
    const { t } = useTranslation();

    const restoreVersion = () => {
        if (!version) return;
        router.post(
            route('knowledge.versions.restore', { page: pageId, version: version.id }),
            {},
            {
                onSuccess: () => onDismiss(),
            },
        );
    };

    return (
        <Dialog
            open={!!version}
            onOpenChange={(open) => {
                if (!open) onDismiss();
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('knowledge.versions.restoreTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('knowledge.versions.restoreDescription')}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" onClick={onDismiss}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        data-test="confirm-restore-version"
                        onClick={restoreVersion}
                    >
                        <RotateCcw aria-hidden />
                        {t('knowledge.versions.restore')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
