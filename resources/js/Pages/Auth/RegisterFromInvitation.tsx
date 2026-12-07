import GuestLayout from '@/layouts/guest-layout';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type PageProps = {
    invitation: {
        token: string;
        workspaceName: string;
        email: string;
        acceptUrl: string;
    };
};

/** Sign-up bound to an invitation (private instances): the address is the
 *  invitation's and cannot be changed — the person chooses a name and a
 *  password, then the acceptance replays and lands them in the workspace,
 *  with no personal workspace. */
export default function RegisterFromInvitation() {
    const { invitation } = usePage<PageProps>().props;
    const { t } = useTranslation();

    // The address rides the form as the invitation's, read-only: the
    // server only accepts that one and never reads another.
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        email: invitation.email,
        password: '',
        password_confirmation: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('invitations.register.store', invitation.token));
    };

    const fieldError = (field: keyof typeof data) =>
        errors[field] ? <p className="text-sm text-destructive">{errors[field]}</p> : null;

    return (
        <GuestLayout>
            <Head title={t('auth.registerFromInvitation.title')} />
            <Card className="w-full py-6">
                <CardContent className="px-6">
                    <h1 className="text-[19px] font-semibold tracking-tight">
                        {t('auth.registerFromInvitation.title')}
                    </h1>
                    <p className="mt-1 mb-4.5 text-sm text-muted-foreground">
                        {t('auth.registerFromInvitation.subtitle', { workspace: invitation.workspaceName })}
                    </p>

                    <form onSubmit={submit} className="grid gap-3" data-test="invitation-register-form">
                        <div className="grid gap-1.5">
                            <Label htmlFor="email">{t('auth.invitation.invitationEmail')}</Label>
                            <Input
                                id="email"
                                type="email"
                                value={data.email}
                                readOnly
                                className="text-muted-foreground"
                                data-test="invitation-register-email"
                            />
                            <p className="text-xs text-muted-foreground">
                                {t('auth.registerFromInvitation.emailNote')}
                            </p>
                            {fieldError('email')}
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="name">{t('auth.register.fullName')}</Label>
                            <Input
                                id="name"
                                placeholder="Camille Riva"
                                required
                                autoFocus
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                aria-invalid={errors.name ? true : undefined}
                            />
                            {fieldError('name')}
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="password">{t('auth.register.password')}</Label>
                            <Input
                                id="password"
                                type="password"
                                placeholder={t('auth.register.passwordHint')}
                                required
                                value={data.password}
                                onChange={(e) => setData('password', e.target.value)}
                                aria-invalid={errors.password ? true : undefined}
                            />
                            {fieldError('password')}
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="password_confirmation">{t('auth.register.confirmPassword')}</Label>
                            <Input
                                id="password_confirmation"
                                type="password"
                                required
                                value={data.password_confirmation}
                                onChange={(e) => setData('password_confirmation', e.target.value)}
                                aria-invalid={errors.password_confirmation ? true : undefined}
                            />
                            {fieldError('password_confirmation')}
                        </div>
                        {/* The maquette sits the submit button 4px under the last field. */}
                        <Button
                            type="submit"
                            size="lg"
                            className="-mt-2 w-full"
                            disabled={processing}
                            data-test="invitation-register-submit"
                        >
                            {t('auth.registerFromInvitation.submit')}
                        </Button>
                    </form>

                    <Link
                        href={invitation.acceptUrl}
                        className="mt-4 block text-center text-[13px] font-medium text-muted-foreground hover:text-foreground"
                        data-test="invitation-register-back"
                    >
                        {t('auth.registerFromInvitation.back')}
                    </Link>
                </CardContent>
            </Card>
        </GuestLayout>
    );
}
