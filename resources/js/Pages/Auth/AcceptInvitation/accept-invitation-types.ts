export interface InvitationSummary {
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
}

export type PageProps = {
    invitation: InvitationSummary;
};
