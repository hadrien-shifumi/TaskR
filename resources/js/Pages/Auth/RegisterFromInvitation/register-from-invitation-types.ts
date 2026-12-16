/** Inertia props of the invitation sign-up page: the invitation it redeems. */
export type PageProps = {
    invitation: {
        token: string;
        workspaceName: string;
        email: string;
        acceptUrl: string;
    };
};
