export type Preset = {
    value: 'custom' | 'mistral' | 'openai' | 'ollama';
    labelKey: string;
    baseUrl: string;
    /** Default embeddings model, empty for custom. */
    model: string;
    /** Default conversational model, null when unknown. */
    chatModel: string | null;
    /** Placeholder key local providers expect. */
    apiKey?: string;
};

export type ModelsLoad =
    | { status: 'idle' }
    | { status: 'pending' }
    | { status: 'ok'; models: string[] }
    | { status: 'empty' }
    | { status: 'failed'; message: string | null };

/** The first validation message a structured 422 refusal carries, if any. */
export const firstErrorMessage = (payload: unknown): string | null => {
    const errors = (payload as { errors?: Record<string, string[]> } | null)?.errors;
    const first = errors ? Object.values(errors).flat()[0] : undefined;

    return typeof first === 'string' && first !== '' ? first : null;
};

/** One answered `{ id }` (or a bare string) → the model id, or nothing. */
const asModelId = (item: unknown): string | null => {
    if (typeof item === 'string') {
        return item !== '' ? item : null;
    }

    const id = (item as { id?: unknown } | null)?.id;

    return typeof id === 'string' && id !== '' ? id : null;
};

/** The provider's answer parsed down to its usable model ids. */
export const modelIdsFrom = (payload: { models?: unknown } | null): string[] =>
    (Array.isArray(payload?.models) ? (payload!.models as unknown[]) : [])
        .map(asModelId)
        .filter((id): id is string => id !== null);

export const PRESETS: Preset[] = [
    {
        value: 'mistral',
        labelKey: 'aiSettings.presetMistral',
        baseUrl: 'https://api.mistral.ai/v1',
        model: 'mistral-embed',
        chatModel: 'mistral-large-latest',
    },
    {
        value: 'openai',
        labelKey: 'aiSettings.presetOpenAI',
        baseUrl: 'https://api.openai.com/v1',
        model: 'text-embedding-3-small',
        chatModel: 'gpt-4o-mini',
    },
    {
        value: 'ollama',
        labelKey: 'aiSettings.presetOllama',
        baseUrl: 'http://localhost:11434/v1',
        model: 'nomic-embed-text',
        chatModel: null,
        apiKey: 'ollama',
    },
    {
        value: 'custom',
        labelKey: 'aiSettings.presetCustom',
        baseUrl: '',
        model: '',
        chatModel: null,
    },
];
