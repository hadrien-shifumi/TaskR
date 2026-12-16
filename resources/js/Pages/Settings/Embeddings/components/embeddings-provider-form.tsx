import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { firstErrorMessage, modelIdsFrom, PRESETS } from '../embeddings-methods';
import type { ModelsLoad } from '../embeddings-methods';
import type { AiSettings, EmbeddingsForm } from '../embeddings-types';
import { EmbeddingsModelSettings } from './embeddings-model-settings';

type ProviderFormProps = {
    settings: AiSettings | null;
    requiredDimensions: number;
    isOwner: boolean;
};

/** The single AI settings form: one shared provider, the assistant's and the
 *  embeddings' models, the optional dimension. Non-owners read it disabled. */
export function EmbeddingsProviderForm({ settings, requiredDimensions, isOwner }: ProviderFormProps) {
    const { t } = useTranslation();

    // One form, one shared provider: the endpoint and the key feed both the
    // assistant and the embeddings; each purpose picks its own model.
    const form = useForm<EmbeddingsForm>({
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

    const selectedPreset = PRESETS.find((candidate) => candidate.value === preset);

    return (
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

            <EmbeddingsModelSettings form={form} models={models} requiredDimensions={requiredDimensions} isOwner={isOwner} />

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
    );
}
