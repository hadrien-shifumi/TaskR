export interface ThreadItem {
    id: string;
    title: string | null;
    createdAt: string | null;
    updatedAt: string | null;
}

export type PageProps = {
    threads: ThreadItem[];
    /** Whether a chat provider is configured for the workspace. */
    chatEnabled: boolean;
};
