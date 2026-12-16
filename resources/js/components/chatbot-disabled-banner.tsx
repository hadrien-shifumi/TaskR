import { useTranslation } from 'react-i18next';

type ChatbotDisabledBannerProps = {
    /** Whether a chat provider is configured for the workspace. */
    chatEnabled: boolean;
};

/** Notice shown on both chatbot pages while no chat provider is configured. */
export function ChatbotDisabledBanner({ chatEnabled }: ChatbotDisabledBannerProps) {
    const { t } = useTranslation();

    if (chatEnabled) {
        return null;
    }

    return (
        <div className="mb-6 rounded-xl border border-border bg-muted/50 p-4" data-test="chatbot-disabled-banner">
            <p className="text-sm font-medium">{t('chatbotPage.disabledTitle')}</p>
            <p className="mt-1 text-sm text-muted-foreground">{t('chatbotPage.disabledDescription')}</p>
        </div>
    );
}
