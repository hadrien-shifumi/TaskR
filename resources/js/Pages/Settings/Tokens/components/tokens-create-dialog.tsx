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
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * Create-token dialog: owns its open flag and its form state. The trigger
 * lives in the settings header; the popup itself portals to the body, so
 * rendering it next to the trigger keeps the original DOM intact.
 */
export function TokensCreateDialog() {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const createForm = useForm({ name: '' });

    const submitCreate = (e: React.FormEvent) => {
        e.preventDefault();
        createForm.post(route('tokens.store'), {
            onSuccess: () => {
                setOpen(false);
                createForm.reset();
            },
        });
    };

    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                {t('tokensPage.newToken')}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('tokensPage.newTokenTitle')}</DialogTitle>
                        <DialogDescription>{t('tokensPage.newTokenDescription')}</DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitCreate} className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="token-name">{t('common.name')}</Label>
                            <Input
                                id="token-name"
                                value={createForm.data.name}
                                onChange={(e) => createForm.setData('name', e.target.value)}
                                placeholder="Agent Claude"
                                required
                                autoFocus
                                aria-invalid={createForm.errors.name ? true : undefined}
                            />
                            {createForm.errors.name ? (
                                <p className="text-sm text-destructive">{createForm.errors.name}</p>
                            ) : null}
                        </div>
                        <DialogFooter>
                            <Button type="submit" disabled={createForm.processing}>
                                {t('tokensPage.createToken')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
