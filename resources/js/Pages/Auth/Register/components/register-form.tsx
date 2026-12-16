import { AuthField } from '@/components/auth-field';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type RegisterFormProps = {
    /** Return target forwarded from the guest page that led here. */
    redirect: string;
};

/** Account + personal workspace creation form of the sign-up card. */
export function RegisterForm({ redirect }: RegisterFormProps) {
    const { t } = useTranslation();
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        workspace_name: '',
        redirect,
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('register.store'));
    };

    return (
        <form onSubmit={submit} className="grid gap-3">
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
                id="email"
                type="email"
                label={t('auth.register.email')}
                placeholder="camille@studionova.fr"
                required
                value={data.email}
                onChange={(event) => setData('email', event.target.value)}
                error={errors.email}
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
            <AuthField
                id="workspace_name"
                label={t('auth.register.workspaceName')}
                placeholder="Studio Nova"
                hint={t('auth.register.workspaceHint')}
                value={data.workspace_name}
                onChange={(event) => setData('workspace_name', event.target.value)}
                error={errors.workspace_name}
            />
            {/* The maquette sits the submit button 4px under the last field. */}
            <Button type="submit" size="lg" className="-mt-2 w-full" disabled={processing}>
                {t('auth.register.submit')}
            </Button>
        </form>
    );
}
