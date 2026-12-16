import { Button } from '@/components/ui/button';
import { router } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

type TokensCreatedCardProps = {
    /** The one-shot token value carried by the flash, shown only here. */
    token: string;
};

/** One-shot card for a freshly created token: copy the value to the
 *  clipboard, then dismiss (the flash value is consumed by the reload). */
export function TokensCreatedCard({ token }: TokensCreatedCardProps) {
    const { t } = useTranslation();
    const [copied, setCopied] = useState(false);

    const copyToken = async () => {
        if (!token) return;
        try {
            await navigator.clipboard.writeText(token);
            setCopied(true);
        } catch {
            // Clipboard unavailable (permissions, insecure context): the
            // value stays visible for a manual copy.
        }
    };

    // Dismissing the card reloads the page: the one-shot flash value is
    // consumed on the next render and the card disappears.
    const dismissCreatedToken = () => {
        router.get(route('settings.tokens'));
    };

    return (
        <div className="mb-4 rounded-xl border bg-card p-5" data-test="token-created-card">
            <p className="mb-2 text-sm text-muted-foreground">
                {t('tokensPage.createdNow')}{' '}
                <strong className="font-medium text-foreground">{t('tokensPage.copyNow')}</strong>
            </p>
            <div
                data-test="token-created-value"
                className="rounded-lg border border-dashed bg-muted/50 px-3 py-2.5 font-mono text-[12.5px] break-all"
            >
                {token}
            </div>
            <div className="mt-2.5 flex items-center gap-2">
                <Button variant="outline" size="sm" onClick={copyToken}>
                    {copied ? <Check aria-hidden /> : <Copy aria-hidden />}
                    {copied ? t('issueShow.copied') : t('tokensPage.copy')}
                </Button>
                <Button variant="ghost" size="sm" onClick={dismissCreatedToken}>
                    {t('tokensPage.iveCopied')}
                </Button>
            </div>
        </div>
    );
}
