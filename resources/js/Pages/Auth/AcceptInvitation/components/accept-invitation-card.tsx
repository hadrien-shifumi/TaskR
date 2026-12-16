import { AuthCard } from '@/components/auth-card';
import { Banner } from '@/components/banner';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from 'react-i18next';
import type { InvitationSummary } from '../accept-invitation-types';
import { AcceptInvitationActions } from './accept-invitation-actions';
import { AcceptInvitationScope } from './accept-invitation-scope';

type AcceptInvitationCardProps = {
    invitation: InvitationSummary;
};

/** Invitation summary card: role, scope and the acceptance actions. */
export function AcceptInvitationCard({ invitation }: AcceptInvitationCardProps) {
    const { t } = useTranslation();
    const isGuest = invitation.role === 'guest';

    return (
        <AuthCard
            title={t('auth.invitation.joinTitle', { workspace: invitation.workspaceName })}
            description={
                <>
                    {t('auth.invitation.invitedBy', { inviter: invitation.inviterName })}{' '}
                    <strong className="font-medium text-foreground">{invitation.workspaceName}</strong>{' '}
                    {t('auth.invitation.asRole')}{' '}
                    <Badge variant="secondary" className="rounded-full bg-secondary text-muted-foreground">
                        {t(`layout.roles.${invitation.role}`)}
                    </Badge>
                    .
                </>
            }
        >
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

            <AcceptInvitationScope projects={invitation.projects} />
            <AcceptInvitationActions invitation={invitation} />
        </AuthCard>
    );
}
