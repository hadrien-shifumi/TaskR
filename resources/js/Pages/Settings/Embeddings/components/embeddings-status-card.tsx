import { Progress } from '@/components/progress';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { ActiveProvider, Vectorization } from '../embeddings-types';

type StatusCardProps = {
    activeProvider: ActiveProvider;
    vectorization: Vectorization;
    isOwner: boolean;
};

/** The status the owner asked for: are the embeddings done, and how far has
 *  the vectorization gone. The rebuild action re-embeds the workspace. */
export function EmbeddingsStatusCard({ activeProvider, vectorization, isOwner }: StatusCardProps) {
    const { t } = useTranslation();

    const reembedWorkspace = () => {
        router.post(route('settings.embeddings.reembed'), {}, { preserveScroll: true });
    };

    const vectorizationPercent = vectorization.total > 0 ? Math.round((vectorization.embedded / vectorization.total) * 100) : 0;

    return (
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
    );
}
