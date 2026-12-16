export type AiSettings = {
    baseUrl: string;
    /** Embeddings model on the shared provider. */
    model: string;
    /** Assistant conversational model on the same provider. */
    chatModel: string | null;
    dimensions: number;
    sendDimensions: boolean;
    hasApiKey: boolean;
};

export type ActiveProvider = {
    source: 'workspace' | 'global' | 'none';
    baseUrl: string | null;
    model: string | null;
    dimensions: number | null;
    hasApiKey: boolean;
    enabled: boolean;
};

/** Vectorization counters: the workspace's issues and how many are embedded. */
export type Vectorization = {
    total: number;
    embedded: number;
};

/** Inertia props of the embeddings settings page. */
export type PageProps = {
    settings: AiSettings | null;
    activeProvider: ActiveProvider;
    vectorization: Vectorization;
    requiredDimensions: number;
};

/** Field shape of the single AI settings form — snake_case, matching the
 *  backend validation keys. */
export type EmbeddingsForm = {
    base_url: string;
    api_key: string;
    model: string;
    chat_model: string;
    dimensions: number | '' | null;
};
