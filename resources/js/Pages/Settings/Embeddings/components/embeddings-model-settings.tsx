import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { InertiaFormProps } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { ModelsLoad } from '../embeddings-methods';
import type { EmbeddingsForm } from '../embeddings-types';

type ModelSettingsProps = {
    /** The form owned by the provider form: the model fields travel in the
     *  same single PUT payload. */
    form: InertiaFormProps<EmbeddingsForm>;
    models: ModelsLoad;
    requiredDimensions: number;
    isOwner: boolean;
};

/** The models half of the AI settings form: the assistant's conversational
 *  model, the embeddings model — each optionally picked from the provider's
 *  loaded list — and the optional dimensions override. */
export function EmbeddingsModelSettings({ form, models, requiredDimensions, isOwner }: ModelSettingsProps) {
    const { t } = useTranslation();

    return (
        <>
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
                    value={form.data.dimensions ?? ''}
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
        </>
    );
}
