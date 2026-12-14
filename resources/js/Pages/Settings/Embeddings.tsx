import { FlashBanner } from '@/components/flash-banner';
import { Progress } from '@/components/progress';
import { SettingsShell } from '@/components/settings-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';

type AiSettings = {
    baseUrl: string;
    /** Embeddings model on the shared provider. */
    model: string;
    /** Assistant conversational model on the same provider. */
    chatModel: string | null;
    dimensions: number;
    sendDimensions: boolean;
    hasApiKey: boolean;
};

type ActiveProvider = {
    source: 'workspace' | 'global' | 'none';
    baseUrl: string | null;
    model: string | null;
    dimensions: number | null;
    hasApiKey: boolean;
    enabled: boolean;
};

type PageProps = {
    settings: AiSettings | null;
    activeProvider: ActiveProvider;
    vectorization: { total: number; embedded: number };
    requiredDimensions: number;
};

type Preset = {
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

type ModelsLoad =
    | { status: 'idle' }
    | { status: 'pending' }
    | { status: 'ok'; models: string[] }
    | { status: 'empty' }
    | { status: 'failed'; message: string | null };

/** The first validation message a structured 422 refusal carries, if any. */
const firstErrorMessage = (payload: unknown): string | null => {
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
const modelIdsFrom = (payload: { models?: unknown } | null): string[] =>
    (Array.isArray(payload?.models) ? (payload!.models as unknown[]) : [])
        .map(asModelId)
        .filter((id): id is string => id !== null);

const PRESETS: Preset[] = [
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

export default function Embeddings() {
    const { settings, activeProvider, vectorization, requiredDimensions } = usePage<PageProps>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();
    const isOwner = workspace?.role === 'owner';

    // One form, one shared provider: the endpoint and the key feed both the
    // assistant and the embeddings; each purpose picks its own model.
    const form = useForm({
        base_url: settings?.baseUrl ?? '',
        api_key: '',
        model: settings?.model ?? '',
        chat_model: settings?.chatModel ?? '',
        dimensions: settings?.sendDimensions ? (settings?.dimensions ?? null) : ('' as number | ''),
    });

    const [preset, setPreset] = useState<string>(() => {
        if (!settings) {
            return '';
        }

        const match = PRESETS.find((candidate) => candidate.baseUrl !== '' && candidate.baseUrl === settings.baseUrl);

        return match ? match.value : 'custom';
    });
    const [probeState, setProbeState] =
        useState<
            { status: 'idle' } | { status: 'pending' } | { status: 'ok'; dimensions: number; latencyMs: number } | { status: 'failed' }
        >({ status: 'idle' });
    const [chatProbeState, setChatProbeState] =
        useState<{ status: 'idle' } | { status: 'pending' } | { status: 'ok'; content: string; latencyMs: number } | { status: 'failed' }>({ status: 'idle' });
    const [models, setModels] = useState<ModelsLoad>({ status: 'idle' });

    // The models menu is fed by the backend: the same candidate-pair
    // resolution as the save flow (a blank key field reuses the stored one),
    // the provider's OpenAI-answer parsed only for `{ data: [{ id }] }`. One
    // shared provider lists the models both purposes pick from.
    const loadModels = () => {
        setModels({ status: 'pending' });

        const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];

        fetch(route('settings.embeddings.models'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
            },
            body: JSON.stringify({
                base_url: form.data.base_url,
                api_key: form.data.api_key,
            }),
        })
            .then(async (response) => {
                const payload = await response.json().catch(() => null);

                if (!response.ok) {
                    setModels({ status: 'failed', message: firstErrorMessage(payload) ?? t('aiSettings.modelsLoadFailed') });

                    return;
                }

                const ids = modelIdsFrom(payload);

                setModels(ids.length > 0 ? { status: 'ok', models: ids } : { status: 'empty' });
            })
            .catch(() => setModels({ status: 'failed', message: null }));
    };

    // A preset is a pre-fill helper: it fills the endpoint and suggests both
    // models without clearing what the owner already typed. An empty write-only
    // key field keeps the stored key.
    const applyPreset = (value: string) => {
        const next = PRESETS.find((candidate) => candidate.value === value);

        setPreset(value);
        setProbeState({ status: 'idle' });
        setChatProbeState({ status: 'idle' });

        if (!next) {
            return;
        }

        form.setData((data) => ({
            ...data,
            base_url: next.baseUrl || data.base_url,
            model: next.model || data.model,
            chat_model: next.chatModel || data.chat_model,
            api_key: next.apiKey ?? data.api_key,
        }));
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        setProbeState({ status: 'idle' });
        setChatProbeState({ status: 'idle' });

        // transform, not setData: the opt-in fields travel as null, never as
        // an empty string, and the payload rides the put as-is.
        form.transform((data) => ({
            ...data,
            dimensions: data.dimensions === '' ? null : data.dimensions,
            chat_model: data.chat_model === '' ? null : data.chat_model,
        }));
        form.put(route('settings.embeddings.update'), { preserveScroll: true });
    };

    const testConnection = () => {
        setProbeState({ status: 'pending' });

        // The test endpoint answers plain JSON (never Inertia): it runs the
        // exact save-time probe without persisting. The CSRF header is set
        // manually — Inertia's handling only covers its own visits.
        const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];

        fetch(route('settings.embeddings.test'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
            },
            body: JSON.stringify({
                base_url: form.data.base_url,
                api_key: form.data.api_key,
                model: form.data.model,
                dimensions: form.data.dimensions === '' ? null : form.data.dimensions,
            }),
        })
            .then((response) => (response.ok ? response.json() : Promise.reject(response.status)))
            .then((payload: { dimensions: number; latencyMs: number }) => {
                setProbeState({ status: 'ok', dimensions: payload.dimensions, latencyMs: payload.latencyMs });
            })
            .catch(() => setProbeState({ status: 'failed' }));
    };

    const testChat = () => {
        setChatProbeState({ status: 'pending' });

        // The assistant probe: a minimal message on the shared provider with
        // the submitted conversational model — the reply content and the
        // latency displayed. The key never travels back.
        const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];

        fetch(route('settings.embeddings.test-chat'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
            },
            body: JSON.stringify({
                base_url: form.data.base_url,
                api_key: form.data.api_key,
                chat_model: form.data.chat_model,
            }),
        })
            .then((response) => (response.ok ? response.json() : Promise.reject(response.status)))
            .then((payload: { content: string; latencyMs: number }) => {
                setChatProbeState({ status: 'ok', content: payload.content, latencyMs: payload.latencyMs });
            })
            .catch(() => setChatProbeState({ status: 'failed' }));
    };

    const reembedWorkspace = () => {
        router.post(route('settings.embeddings.reembed'), {}, { preserveScroll: true });
    };

    const selectedPreset = PRESETS.find((candidate) => candidate.value === preset);
    const vectorizationPercent = vectorization.total > 0 ? Math.round((vectorization.embedded / vectorization.total) * 100) : 0;

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell title={t('settings.sections.embeddings')} description={t('aiSettings.description')}>
                <Head title={t('settings.sections.embeddings')} />

                <FlashBanner />

                {/* The status the owner asked for: are the embeddings done,
                    and how far has the vectorization gone. */}
                <div className="grid gap-3 rounded-xl border bg-card p-5" data-test="embeddings-status">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-2">
                            <h3 className="text-sm font-medium">{t('aiSettings.statusTitle')}</h3>
                            <Badge
                                variant="secondary"
                                className={activeProvider.enabled ? 'bg-success/10 text-success-strong' : 'bg-muted text-muted-foreground'}
                                data-test="embeddings-status-badge"
                            >
                                {activeProvider.enabled ? t('aiSettings.statusActive') : t('aiSettings.statusInactive')}
                            </Badge>
                        </div>
                        <Button type="button" variant="outline" size="sm" disabled={!isOwner} onClick={reembedWorkspace} data-test="embeddings-reembed">
                            {t('aiSettings.reembed')}
                        </Button>
                    </div>

                    <div className="grid gap-1.5">
                        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <span className="text-muted-foreground">{t('aiSettings.vectorizationLabel')}</span>
                            <span data-test="vectorization-count">
                                {vectorization.total > 0
                                    ? t('aiSettings.vectorizationProgress', { embedded: vectorization.embedded, total: vectorization.total })
                                    : t('aiSettings.vectorizationNone')}
                            </span>
                        </div>
                        {vectorization.total > 0 ? (
                            <Progress value={vectorizationPercent} color={vectorization.embedded >= vectorization.total ? 'success' : 'accent'} />
                        ) : null}
                    </div>

                    <p className="text-xs text-muted-foreground">{t('aiSettings.reembedHint')}</p>
                </div>

                {/* The single AI settings form: one shared provider, the
                    assistant's and the embeddings' models, the optional
                    dimension. Non-owners read it disabled. */}
                <form onSubmit={submit} className="grid gap-5 rounded-xl border bg-card p-5" data-test="ai-settings-form">
                    <div className="grid gap-2">
                        <Label htmlFor="ai-preset">{t('aiSettings.providerLabel')}</Label>
                        <Select value={preset || undefined} onValueChange={(value) => value && applyPreset(value)}>
                            <SelectTrigger id="ai-preset" className="w-80" data-test="ai-preset">
                                <SelectValue>{selectedPreset ? t(selectedPreset.labelKey) : t('aiSettings.providerPlaceholder')}</SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                {PRESETS.map((candidate) => (
                                    <SelectItem key={candidate.value} value={candidate.value}>
                                        {t(candidate.labelKey)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="ai-base-url">{t('aiSettings.baseUrlLabel')}</Label>
                        <div className="flex flex-wrap items-center gap-2">
                            <Input
                                id="ai-base-url"
                                type="url"
                                className="min-w-0 flex-1 font-mono"
                                placeholder={t('aiSettings.baseUrlPlaceholder')}
                                value={form.data.base_url}
                                onChange={(e) => form.setData('base_url', e.target.value)}
                                disabled={!isOwner}
                                aria-invalid={form.errors.base_url ? true : undefined}
                                data-test="ai-base-url"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                disabled={!isOwner || models.status === 'pending'}
                                onClick={loadModels}
                                data-test="ai-models-load"
                            >
                                {models.status === 'pending' ? t('aiSettings.modelsLoading') : t('aiSettings.loadModels')}
                            </Button>
                        </div>
                        {form.errors.base_url ? (
                            <p className="text-sm text-destructive" data-test="ai-base-url-error">
                                {form.errors.base_url}
                            </p>
                        ) : null}
                        {models.status === 'empty' ? (
                            <p className="text-sm text-muted-foreground" data-test="ai-models-empty">
                                {t('aiSettings.modelsEmpty')}
                            </p>
                        ) : null}
                        {models.status === 'failed' ? (
                            <p className="text-sm text-destructive" data-test="ai-models-error">
                                {models.message ?? t('aiSettings.modelsLoadFailed')}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="ai-api-key">{t('aiSettings.apiKeyLabel')}</Label>
                        <Input
                            id="ai-api-key"
                            type="password"
                            autoComplete="new-password"
                            className="font-mono"
                            placeholder={settings?.hasApiKey ? '••••••••' : ''}
                            value={form.data.api_key}
                            onChange={(e) => form.setData('api_key', e.target.value)}
                            disabled={!isOwner}
                            aria-invalid={form.errors.api_key ? true : undefined}
                            data-test="ai-api-key"
                        />
                        <p className="text-sm text-muted-foreground">{t('aiSettings.apiKeyHint')}</p>
                        {form.errors.api_key ? (
                            <p className="text-sm text-destructive" data-test="ai-api-key-error">
                                {form.errors.api_key}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="ai-chat-model">{t('aiSettings.chatModelLabel')}</Label>
                        <Input
                            id="ai-chat-model"
                            className="font-mono"
                            placeholder={t('aiSettings.chatModelPlaceholder')}
                            value={form.data.chat_model}
                            onChange={(e) => form.setData('chat_model', e.target.value)}
                            disabled={!isOwner}
                            aria-invalid={form.errors.chat_model ? true : undefined}
                            data-test="ai-chat-model"
                        />
                        {models.status === 'ok' ? (
                            <Select value={form.data.chat_model || undefined} onValueChange={(value) => value && form.setData('chat_model', value)}>
                                <SelectTrigger className="font-mono" data-test="ai-chat-models-select">
                                    <SelectValue>{form.data.chat_model || t('aiSettings.modelsChoose')}</SelectValue>
                                </SelectTrigger>
                                <SelectContent className="max-h-72">
                                    {models.models.map((id) => (
                                        <SelectItem key={id} value={id} className="font-mono">
                                            {id}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        ) : null}
                        <p className="text-sm text-muted-foreground">{t('aiSettings.chatModelHint')}</p>
                        {form.errors.chat_model ? (
                            <p className="text-sm text-destructive" data-test="ai-chat-model-error">
                                {form.errors.chat_model}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="ai-model">{t('aiSettings.modelLabel')}</Label>
                        <Input
                            id="ai-model"
                            className="font-mono"
                            value={form.data.model}
                            onChange={(e) => form.setData('model', e.target.value)}
                            disabled={!isOwner}
                            aria-invalid={form.errors.model ? true : undefined}
                            data-test="ai-model"
                        />
                        {models.status === 'ok' ? (
                            <Select value={form.data.model || undefined} onValueChange={(value) => value && form.setData('model', value)}>
                                <SelectTrigger className="font-mono" data-test="ai-models-select">
                                    <SelectValue>{form.data.model || t('aiSettings.modelsChoose')}</SelectValue>
                                </SelectTrigger>
                                <SelectContent className="max-h-72">
                                    {models.models.map((id) => (
                                        <SelectItem key={id} value={id} className="font-mono">
                                            {id}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        ) : null}
                        {form.errors.model ? (
                            <p className="text-sm text-destructive" data-test="ai-model-error">
                                {form.errors.model}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="ai-dimensions">{t('aiSettings.dimensionsLabel')}</Label>
                        <Input
                            id="ai-dimensions"
                            type="number"
                            min={1}
                            max={8192}
                            className="w-40"
                            placeholder={String(requiredDimensions)}
                            value={form.data.dimensions}
                            onChange={(e) => form.setData('dimensions', e.target.value === '' ? '' : Number(e.target.value))}
                            disabled={!isOwner}
                            aria-invalid={form.errors.dimensions ? true : undefined}
                            data-test="ai-dimensions"
                        />
                        <p className="text-sm text-muted-foreground">{t('aiSettings.dimensionsHint')}</p>
                        {form.errors.dimensions ? (
                            <p className="text-sm text-destructive" data-test="ai-dimensions-error">
                                {form.errors.dimensions}
                            </p>
                        ) : null}
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        <Button type="submit" disabled={!isOwner || form.processing} data-test="ai-save">
                            {t('aiSettings.save')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={!isOwner || probeState.status === 'pending'}
                            onClick={testConnection}
                            data-test="ai-test-embeddings"
                        >
                            {probeState.status === 'pending' ? t('aiSettings.testingEmbeddings') : t('aiSettings.testEmbeddings')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={!isOwner || chatProbeState.status === 'pending'}
                            onClick={testChat}
                            data-test="ai-test-chat"
                        >
                            {chatProbeState.status === 'pending' ? t('aiSettings.testingChat') : t('aiSettings.testChat')}
                        </Button>
                        {probeState.status === 'ok' ? (
                            <p className="text-sm" data-test="ai-test-embeddings-result">
                                {t('aiSettings.testEmbeddingsOk', { dimensions: probeState.dimensions, latency: probeState.latencyMs })}
                            </p>
                        ) : null}
                        {probeState.status === 'failed' ? (
                            <p className="text-sm text-destructive" data-test="ai-test-embeddings-failed">
                                {t('aiSettings.testEmbeddingsFailed')}
                            </p>
                        ) : null}
                        {chatProbeState.status === 'ok' ? (
                            <p className="text-sm" data-test="ai-test-chat-result">
                                {t('aiSettings.testChatOk', { content: chatProbeState.content, latency: chatProbeState.latencyMs })}
                            </p>
                        ) : null}
                        {chatProbeState.status === 'failed' ? (
                            <p className="text-sm text-destructive" data-test="ai-test-chat-failed">
                                {t('aiSettings.testChatFailed')}
                            </p>
                        ) : null}
                    </div>
                </form>
            </SettingsShell>
        </AppLayout>
    );
}