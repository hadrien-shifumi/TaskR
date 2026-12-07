import GuestLayout from '@/layouts/guest-layout';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';

/** Landing screen of an account that belongs to no workspace yet: what
 *  happened, how to get in (an invitation), a way out — and for whoever
 *  may open workspaces on this instance (auth.canCreateWorkspace), the
 *  creation form. Everything comes from the shared props. */
export default function NoWorkspace() {
    const { auth } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const form = useForm({ name: '' });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(route('workspaces.store'));
    };

    return (
        <GuestLayout>
            <Head title={t('auth.noWorkspace.title')} />
            <Card className="w-full py-6">
                <CardContent className="px-6">
                    <h1 className="text-[19px] font-semibold tracking-tight">{t('auth.noWorkspace.title')}</h1>
                    <p className="mt-1 mb-4.5 text-sm text-muted-foreground" data-test="no-workspace-message">
                        {t('auth.noWorkspace.message', { email: auth.user?.email ?? '' })}
                    </p>

                    {auth.canCreateWorkspace ? (
                        <form onSubmit={submit} className="grid gap-3" data-test="no-workspace-create-form">
                            <p className="text-sm text-muted-foreground">{t('auth.noWorkspace.createHint')}</p>
                            <div className="grid gap-1.5">
                                <Label htmlFor="workspace-name">{t('common.name')}</Label>
                                <Input
                                    id="workspace-name"
                                    placeholder="Studio Nova"
                                    autoFocus
                                    value={form.data.name}
                                    onChange={(event) => form.setData('name', event.target.value)}
                                    aria-invalid={form.errors.name ? true : undefined}
                                />
                                {form.errors.name ? (
                                    <p className="text-sm text-destructive">{form.errors.name}</p>
                                ) : null}
                            </div>
                            <Button
                                type="submit"
                                size="lg"
                                className="w-full"
                                disabled={form.processing}
                                data-test="no-workspace-create-submit"
                            >
                                {t('auth.noWorkspace.create')}
                            </Button>
                        </form>
                    ) : (
                        <p className="text-sm text-muted-foreground" data-test="no-workspace-hint">
                            {t('auth.noWorkspace.hint')}
                        </p>
                    )}

                    <Button
                        type="button"
                        variant="ghost"
                        className="mt-3 w-full"
                        onClick={() => router.post(route('logout'))}
                        data-test="no-workspace-logout"
                    >
                        {t('layout.logOut')}
                    </Button>
                </CardContent>
            </Card>
        </GuestLayout>
    );
}
