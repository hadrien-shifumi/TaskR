/** A row of the project roster table. */
export interface ProjectMemberRow {
    id: number;
    name: string;
    email: string;
    role: 'owner' | 'manager' | 'member' | 'guest';
    joinedAt: string | null;
    canManageRow: boolean;
}

/** A workspace member the roster can still accept. */
export interface AvailableMember {
    id: number;
    name: string;
    email: string;
}

/** Inertia props of the project members page. */
export type PageProps = {
    project: {
        id: string;
        name: string;
    };
    members: ProjectMemberRow[];
    availableMembers: AvailableMember[];
    canManage: boolean;
    assignableRoles: string[];
};
