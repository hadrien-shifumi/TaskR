import { AuthField } from '@/components/auth-field';
import { Banner } from '@/components/banner';
import { Button } from '@/components/ui/button';
import { useForm, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

/** Reset-link request form, preceded by the generic status flash. */
export function ForgotPasswordForm() {
    const { t } = useTranslation();
    const { flash } = usePage<{ flash?: { status?: string } }>().props;
    const { data, setData, post, processing, errors } = useForm({
        email: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('password.email'));
    };

    return (
        <>
            {flash?.status ? (
                <Banner variant="info" role="status" className="mb-4 rounded-md text-[13px]" data-test="forgot-flash">
                    {flash.status}
                </Banner>
            ) : null}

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
