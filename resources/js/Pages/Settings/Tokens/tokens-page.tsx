import { Banner } from '@/components/banner';
import { FlashBanner } from '@/components/flash-banner';
import { SettingsShell } from '@/components/settings-shell';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import type { PageSharedProps } from '@/types';
import { TokensCreateDialog } from './components/tokens-create-dialog';
import { TokensCreatedCard } from './components/tokens-created-card';
import { TokensTable } from './components/tokens-table';
import type { PageProps } from './tokens-types';

/** Personal API tokens (settings): the table plus the create dialog and
 *  the one-shot card exposing a freshly created token value. */
export default function Tokens() {
    const { tokens } = usePage<PageProps>().props;
    const { flash } = usePage<{ flash?: { status?: string; newToken?: string } }>().props;
    const { workspace } = usePage<PageSharedProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout title={t('settings.pageTitle')} subtitle={workspace?.name}>
            <SettingsShell
                title={t('settings.sections.tokens')}
                description={t('tokensPage.description')}
                memberReadOnly={false}
                actions={<TokensCreateDialog />}
            >
                <Head title={t('settings.sections.tokens')} />

                <FlashBanner />

                <Banner variant="warning" className="mb-4">
                    {t('tokensPage.bannerPrefix')} <strong>{t('tokensPage.bannerWord')}</strong>
                    {t('tokensPage.bannerSuffix')}
                </Banner>

                {flash?.newToken ? (
                    // Keyed by the token value: creating again remounts the
                    // card fresh, so its copy state resets like the one-shot
                    // flash does.
                    <TokensCreatedCard key={flash.newToken} token={flash.newToken} />
                ) : null}

                <TokensTable tokens={tokens} />
            </SettingsShell>
        </AppLayout>
    );
}
