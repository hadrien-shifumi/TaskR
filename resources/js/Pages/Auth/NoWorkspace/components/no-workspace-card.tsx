import { AuthCard } from '@/components/auth-card';
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { NoWorkspaceCreateForm } from './no-workspace-create-form';

type NoWorkspaceCardProps = {
    /** Address the account is signed in with — shown in the message. */
    email: string;
    /** Whether this account may open a workspace on this instance. */
    canCreateWorkspace: boolean;
};

/** No-workspace card: the message, then the creation form for whoever may
 *  open a workspace, the invitation hint for the others. */
export function NoWorkspaceCard({ email, canCreateWorkspace }: NoWorkspaceCardProps) {
    const { t } = useTranslation();

    return (
        <AuthCard
            title={t('auth.noWorkspace.title')}
            description={<span data-test="no-workspace-message">{t('auth.noWorkspace.message', { email })}</span>}
            footer={
                <Button
                    type="button"
                    variant="ghost"
                    className="mt-3 w-full"
                    onClick={() => router.post(route('logout'))}
                    data-test="no-workspace-logout"
                >
                    {t('layout.logOut')}
                </Button>
            }
        >
            {canCreateWorkspace ? (
                <NoWorkspaceCreateForm />
            ) : (
                <p className="text-sm text-muted-foreground" data-test="no-workspace-hint">
                    {t('auth.noWorkspace.hint')}
                </p>
            )}
        </AuthCard>
    );
}
