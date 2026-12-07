import GuestLayout from '@/layouts/guest-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Banner } from '@/components/banner';
import { Head, router, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

type PageProps = {
    invitation: {
        workspaceName: string;
        inviterName: string;
        email: string;
        role: string;
        projects: { name: string; role: string }[];
        acceptUrl: string;
        /** Sign-up bound to this invitation (address imposed) — private
         *  instances only; null on a public one, which keeps the ordinary
         *  sign-up through the login page's tab. */
        registerUrl?: string | null;
    };
};

/** Guest landing page for an invitation link: the acceptance itself happens
 * after login, which is forwarded the acceptance URL as return target. A
 *  person without account signs in through the invitation-bound sign-up
 *  when the instance offers one (registerUrl). */
export default function AcceptInvitation() {
    const { invitation } = usePage<PageProps>().props;
    const { t } = useTranslation();
    const isGuest = invitation.role === 'guest';

    return (
        <GuestLayout>
            <Head title={t('auth.invitation.joinTitle', { workspace: invitation.workspaceName })} />
            <Card className="w-full py-6">
                <CardContent className="px-6">
                    <h1 className="text-[19px] font-semibold tracking-tight">
                        {t('auth.invitation.joinTitle', { workspace: invitation.workspaceName })}
                    </h1>
                    <p className="mt-1 mb-4.5 text-sm text-muted-foreground">
                        {t('auth.invitation.invitedBy', { inviter: invitation.inviterName })}{' '}
                        <strong className="font-medium text-foreground">{invitation.workspaceName}</strong>{' '}
                        {t('auth.invitation.asRole')}{' '}
                        <Badge variant="secondary" className="rounded-full bg-secondary text-muted-foreground">
                            {t(`layout.roles.${invitation.role}`)}
                        </Badge>
                        .
                    </p>

                    <Banner variant="info" className="mb-4 rounded-md text-[13px]">
                        {isGuest ? (
                            <>
                                {t('auth.invitation.guestPrefix')}{' '}
                                <strong>{t('auth.invitation.guestRole')}</strong>
                                {t('auth.invitation.guestSuffix')}
                            </>
                        ) : (
                            <>
                                {t('auth.invitation.memberPrefix')}{' '}
                                <strong>{t('auth.invitation.memberRole')}</strong>
                                {t('auth.invitation.memberSuffix')}
                            </>
                        )}
                    </Banner>

                    {invitation.projects.length > 0 ? (
                        <div className="grid gap-1.5 mb-4">
                            <Label htmlFor="invitation-projects">
                                {t('auth.invitation.scopeLabel')}
                            </Label>
                            <div className="flex flex-wrap gap-2">
                                {invitation.projects.map((project) => (
                                    <Badge
                                        key={project.name}
                                        variant="secondary"
                                        className="rounded-full bg-secondary text-muted-foreground"
                                    >
                                        {project.name} · {t(`layout.roles.${project.role}`)}
                                    </Badge>
                                ))}
                            </div>
                        </div>
                    ) : null}

                    <form className="grid gap-3" onSubmit={(e) => { e.preventDefault(); }} data-test="invitation-form">
                        <div className="grid gap-1.5">
                            <Label htmlFor="invitation-email">{t('auth.invitation.invitationEmail')}</Label>
                            <Input
                                id="invitation-email"
                                type="email"
                                value={invitation.email}
                                readOnly
                                className="text-muted-foreground"
                                data-test="invitation-email"
                            />
                        </div>
                        <Button
                            type="button"
                            size="lg"
                            className="w-full"
                            onClick={() => router.get(route('login'), { redirect: invitation.acceptUrl })}
                            data-test="invitation-accept"
                        >
                            {t('auth.invitation.accept')}
                        </Button>
                        {invitation.registerUrl ? (
                            <>
                                <p
                                    className="text-center text-[13px] text-muted-foreground"
                                    data-test="invitation-register-hint"
                                >
                                    {t('auth.invitation.registerHint', {
                                        workspace: invitation.workspaceName,
                                    })}
                                </p>
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="w-full"
                                    onClick={() => router.get(invitation.registerUrl ?? '')}
                                    data-test="invitation-register"
                                >
                                    {t('auth.invitation.register')}
                                </Button>
                            </>
                        ) : null}
                        <Button
                            type="button"
                            variant="ghost"
                            className="w-full"
                            onClick={() => router.get(route('login'))}
                            data-test="invitation-decline"
                        >
                            {t('auth.invitation.decline')}
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </GuestLayout>
    );
}
