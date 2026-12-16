import { ChatbotDisabledBanner } from '@/components/chatbot-disabled-banner';
import AppLayout from '@/layouts/app-layout';
import { displayThreadTitle } from '@/lib/chat';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { ShowConversation } from './components/show-conversation';
import type { PageProps } from './show-types';

/**
 * One conversation: the transcript, the composer, and the assistant's
 * reply streaming in live. The composer posts JSON to the conversation
 * (no page reload); the turn's events — fragments, tool states, the
 * settle — arrive on the thread's private channel and write into the
 * transcript in place.
 */
export default function Show() {
    const { thread, messages, chatEnabled } = usePage<PageProps>().props;
    const { t } = useTranslation();

    const threadTitle = displayThreadTitle(thread.title, t('chatbotPage.untitledThread'));

    return (
        <AppLayout
            title={threadTitle}
            leading={
                <Link
                    href={route('chatbot.index')}
                    data-test="chatbot-back"
                    className="flex items-center gap-1 text-sm text-muted-foreground transition-colors hover:text-foreground"
                >
                    <ArrowLeft aria-hidden className="size-4" />
                    <span className="hidden sm:inline">{t('chatbotPage.backToThreads')}</span>
                </Link>
            }
        >
            <Head title={`${t('chatbotPage.title')} — ${threadTitle}`} />

            <ChatbotDisabledBanner chatEnabled={chatEnabled} />

            <ShowConversation thread={thread} initialMessages={messages} chatEnabled={chatEnabled} />
        </AppLayout>
    );
}
