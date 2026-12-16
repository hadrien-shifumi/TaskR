/** One workspace member row of the members table. */
export interface MemberRow {
    id: number;
    name: string;
    email: string;
    role: 'owner' | 'member' | 'guest';
    joinedAt: string | null;
}

/** One pending invitation row of the members table. */
export interface InvitationRow {
    id: string;
    email: string;
    role: 'member' | 'guest';
    projects: { name: string; role: string }[];
    status: 'sent' | 'expired';
    invitedAt: string | null;
}

/** One project option offered by the invite dialog's scope picker. */
export interface ProjectOption {
    id: string;
    name: string;
}

/** Role granted to an invited user on a project picked in the invite dialog. */
export type InviteProjectRole = 'manager' | 'member' | 'guest';

/** A project picked in the invite dialog, snake_case as the endpoint expects. */
export interface InviteProject {
    project_id: string;
    role: InviteProjectRole;
}

/** Inertia props of the settings members page. */
export type PageProps = {
    members: MemberRow[];
    invitations: InvitationRow[];
    projects: ProjectOption[];
};
