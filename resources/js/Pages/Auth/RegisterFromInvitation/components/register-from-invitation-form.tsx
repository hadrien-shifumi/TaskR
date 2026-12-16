import { AuthField } from '@/components/auth-field';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type RegisterFromInvitationFormProps = {
    /** Invitation token the acceptance is replayed with. */
    token: string;
    /** The invitation's address: shown read-only, never edited. */
    email: string;
};

/** Sign-up form of the invitation card: name + password, fixed address. */
export function RegisterFromInvitationForm({ token, email }: RegisterFromInvitationFormProps) {
    const { t } = useTranslation();
    // The address rides the form as the invitation's, read-only: the
    // server only accepts that one and never reads another.
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        email,
        password: '',
        password_confirmation: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('invitations.register.store', token));
    };

    return (
        <form onSubmit={submit} className="grid gap-3" data-test="invitation-register-form">
            <AuthField
                id="email"
                type="email"
                label={t('auth.invitation.invitationEmail')}
                value={data.email}
                readOnly
                className="text-muted-foreground"
                hint={t('auth.registerFromInvitation.emailNote')}
                error={errors.email}
                data-test="invitation-register-email"
            />
            <AuthField
                id="name"
                label={t('auth.register.fullName')}
                placeholder="Camille Riva"
                required
                autoFocus
                value={data.name}
                onChange={(event) => setData('name', event.target.value)}
                error={errors.name}
            />
            <AuthField
                id="password"
                type="password"
                label={t('auth.register.password')}
                placeholder={t('auth.register.passwordHint')}
                required
                value={data.password}
                onChange={(event) => setData('password', event.target.value)}
                error={errors.password}
            />
            <AuthField
                id="password_confirmation"
                type="password"
                label={t('auth.register.confirmPassword')}
                required
                value={data.password_confirmation}
                onChange={(event) => setData('password_confirmation', event.target.value)}
                error={errors.password_confirmation}
            />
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
    );
}
