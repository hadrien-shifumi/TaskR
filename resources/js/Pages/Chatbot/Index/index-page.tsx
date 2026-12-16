import { ChatbotDisabledBanner } from '@/components/chatbot-disabled-banner';
import AppLayout from '@/layouts/app-layout';
import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { IndexStartConversation } from './components/index-start-conversation';
import { IndexThreadsList } from './components/index-threads-list';
import type { PageProps } from './index-types';

/**
 * The Chatbot section's landing page: the conversations of the current
 * user, most recently active first, and the composer that opens a new
 * one. The send is a plain JSON post to the chat endpoint (no page
 * reload) — a 202 accepts the turn, then the page visits the new
 * conversation where the answer streams in.
 */
export default function Index() {
    const { threads, chatEnabled } = usePage<PageProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout
            title={t('chatbotPage.title')}
            subtitle={t('chatbotPage.subtitle')}
        >
            <Head title={t('chatbotPage.title')} />

            <ChatbotDisabledBanner chatEnabled={chatEnabled} />

            <IndexStartConversation chatEnabled={chatEnabled} />

            <IndexThreadsList threads={threads} />
        </AppLayout>
    );
}
