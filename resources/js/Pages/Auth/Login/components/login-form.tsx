import { AuthField } from '@/components/auth-field';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Link, useForm } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type LoginFormProps = {
    /** Return target forwarded from the guest page that led here. */
    redirect: string;
};

/** Credentials form of the login card. */
export function LoginForm({ redirect }: LoginFormProps) {
    const { t } = useTranslation();
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
        remember: false,
        redirect,
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('login.attempt'));
    };

    return (
        <form onSubmit={submit} className="grid gap-3">
            <AuthField
                id="email"
                type="email"
                label={t('auth.login.email')}
                placeholder="camille@studionova.fr"
                required
                autoFocus
                value={data.email}
                onChange={(event) => setData('email', event.target.value)}
                error={errors.email}
                data-test="login-email"
            />
            <AuthField
                id="password"
                type="password"
                label={t('auth.login.password')}
                placeholder="••••••••"
                required
                value={data.password}
                onChange={(event) => setData('password', event.target.value)}
                error={errors.password}
                data-test="login-password"
            />
            <div className="flex items-center gap-2">
                <Checkbox
                    id="remember"
                    checked={data.remember}
                    onCheckedChange={(checked) => setData('remember', checked === true)}
                />
                <Label htmlFor="remember" className="text-sm font-normal">
                    {t('auth.login.remember')}
                </Label>
                <Link
                    href={route('password.request')}
                    className="ml-auto text-[13px] font-medium text-muted-foreground hover:text-foreground"
                    data-test="login-forgot-link"
                >
                    {t('auth.login.forgot')}
                </Link>
            </div>
            {/* The maquette sits the submit button 4px under the last field. */}
            <Button type="submit" size="lg" className="-mt-2 w-full" disabled={processing} data-test="login-submit">
                {t('auth.login.submit')}
            </Button>
        </form>
    );
}
