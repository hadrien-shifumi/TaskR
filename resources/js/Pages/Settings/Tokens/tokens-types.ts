/** One personal access token row of the table, as the responder sends it. */
export interface TokenRow {
    id: number;
    name: string;
    createdAt: string;
    lastUsedAt?: string | null;
}

/** Inertia props of the settings tokens page. */
export type PageProps = {
    tokens: TokenRow[];
};
