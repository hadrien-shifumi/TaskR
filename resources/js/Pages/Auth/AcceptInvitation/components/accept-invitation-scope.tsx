import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { useTranslation } from 'react-i18next';
import type { InvitationSummary } from '../accept-invitation-types';

type AcceptInvitationScopeProps = {
    projects: InvitationSummary['projects'];
};

/** Projects the invitation grants access to, with the role held on each. */
export function AcceptInvitationScope({ projects }: AcceptInvitationScopeProps) {
    const { t } = useTranslation();

    if (projects.length === 0) {
        return null;
    }

    return (
        <div className="grid gap-1.5 mb-4">
            <Label htmlFor="invitation-projects">{t('auth.invitation.scopeLabel')}</Label>
            <div id="invitation-projects" className="flex flex-wrap gap-2">
                {projects.map((project) => (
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
    );
}
