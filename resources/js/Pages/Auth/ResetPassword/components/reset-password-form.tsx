import { AuthField } from '@/components/auth-field';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type ResetPasswordFormProps = {
    token: string;
    /** Address from the reset link, pre-filled and editable. */
    email: string;
};

/** New-password form of the reset card. */
export function ResetPasswordForm({ token, email }: ResetPasswordFormProps) {
    const { t } = useTranslation();
    const { data, setData, post, processing, errors } = useForm({
        token,
        email,
        password: '',
        password_confirmation: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('password.update'));
    };

    return (
        <form onSubmit={submit} className="grid gap-3" data-test="reset-password-form">
            <input type="hidden" name="token" value={data.token} />
            <AuthField
                id="email"
                type="email"
                label={t('auth.reset.email')}
                required
                value={data.email}
                onChange={(event) => setData('email', event.target.value)}
                error={errors.email}
                data-test="reset-email"
            />
            <AuthField
                id="password"
                type="password"
                label={t('auth.reset.password')}
                required
                value={data.password}
                onChange={(event) => setData('password', event.target.value)}
                hint={t('auth.reset.passwordHint')}
                error={errors.password}
                data-test="reset-password"
            />
            <AuthField
                id="password_confirmation"
                type="password"
                label={t('auth.reset.confirmPassword')}
                required
                value={data.password_confirmation}
                onChange={(event) => setData('password_confirmation', event.target.value)}
                error={errors.password_confirmation}
                data-test="reset-password-confirmation"
            />
            <Button type="submit" size="lg" className="w-full" disabled={processing} data-test="reset-submit">
                {t('auth.reset.submit')}
            </Button>
        </form>
    );
}
