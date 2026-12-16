import { AuthField } from '@/components/auth-field';
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { InvitationSummary } from '../accept-invitation-types';

type AcceptInvitationActionsProps = {
    invitation: InvitationSummary;
};

/** Invitation acceptance form: accept through login, optional bound sign-up, decline. */
export function AcceptInvitationActions({ invitation }: AcceptInvitationActionsProps) {
    const { t } = useTranslation();

    return (
        <form className="grid gap-3" onSubmit={(e) => { e.preventDefault(); }} data-test="invitation-form">
            <AuthField
                id="invitation-email"
                type="email"
                value={invitation.email}
                readOnly
                className="text-muted-foreground"
                data-test="invitation-email"
                label={t('auth.invitation.invitationEmail')}
            />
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
    );
}
