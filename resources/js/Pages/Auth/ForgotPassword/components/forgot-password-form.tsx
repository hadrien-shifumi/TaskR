import { AuthField } from '@/components/auth-field';
import { FlashBanner } from '@/components/flash-banner';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

/** Reset-link request form, preceded by the generic status flash. */
export function ForgotPasswordForm() {
    const { t } = useTranslation();
    const { data, setData, post, processing, errors } = useForm({
        email: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('password.email'));
    };

    return (
        <>
            <FlashBanner data-test="forgot-flash" />

            <form onSubmit={submit} className="grid gap-3" data-test="forgot-password-form">
                <AuthField
                    id="email"
                    type="email"
                    label={t('auth.forgot.email')}
                    placeholder="camille@studionova.fr"
                    required
                    autoFocus
                    value={data.email}
                    onChange={(event) => setData('email', event.target.value)}
                    error={errors.email}
                    data-test="forgot-email"
                />
                <Button type="submit" size="lg" className="w-full" disabled={processing} data-test="forgot-submit">
                    {t('auth.forgot.submit')}
                </Button>
            </form>
        </>
    );
}
