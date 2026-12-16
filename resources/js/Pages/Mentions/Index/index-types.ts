/** Where the mention was written: the source alias the backend stores on the row. */
export type MentionSource = 'comment' | 'issue' | 'knowledge_page';

/** One row of the mentions list: who mentioned the user, where, and the read state. */
export interface MentionItem {
    id: string;
    type: 'user' | 'project';
    sourceType: MentionSource;
    sourceTitle: string;
    authorName: string;
    excerpt: string;
    readAt: string | null;
    createdAt: string | null;
}

/** Inertia props of the mentions page. */
export type PageProps = {
    mentions: MentionItem[];
    unreadCount: number;
};
