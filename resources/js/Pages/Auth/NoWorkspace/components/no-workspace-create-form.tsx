import { AuthField } from '@/components/auth-field';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

/** Workspace creation form of the no-workspace card. */
export function NoWorkspaceCreateForm() {
    const { t } = useTranslation();
    const form = useForm({ name: '' });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(route('workspaces.store'));
    };

    return (
        <form onSubmit={submit} className="grid gap-3" data-test="no-workspace-create-form">
            <p className="text-sm text-muted-foreground">{t('auth.noWorkspace.createHint')}</p>
            <AuthField
                id="workspace-name"
                label={t('common.name')}
                placeholder="Studio Nova"
                autoFocus
                value={form.data.name}
                onChange={(event) => form.setData('name', event.target.value)}
                error={form.errors.name}
            />
            <Button type="submit" size="lg" className="w-full" disabled={form.processing} data-test="no-workspace-create-submit">
                {t('auth.noWorkspace.create')}
            </Button>
        </form>
    );
}
