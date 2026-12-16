import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { postChatJson } from '@/lib/chat';
import { router } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';

type IndexStartConversationProps = {
    /** Whether a chat provider is configured for the workspace. */
    chatEnabled: boolean;
};

/**
 * The composer that opens a new conversation: a plain JSON post to the
 * chat endpoint (no page reload) — a 202 accepts the turn, then the page
 * visits the new conversation where the answer streams in.
 */
export function IndexStartConversation({ chatEnabled }: IndexStartConversationProps) {
    const { t } = useTranslation();
    const [content, setContent] = useState('');
    const [starting, setStarting] = useState(false);
    const [startFailed, setStartFailed] = useState(false);

    const startConversation = (event: FormEvent) => {
        event.preventDefault();

        if (!chatEnabled || content.trim() === '' || starting) {
            return;
        }

        setStarting(true);
        setStartFailed(false);

        // The composer posts JSON to the existing chat endpoint — the
        // 202 carries the new thread's ids; Inertia's visit goes to it
        // without a full reload (the answer streams there).
        void postChatJson<{ threadId: string }>(route('chat.threads.store'), { content })
            .then((turn) => {
                router.visit(route('chatbot.show', turn.threadId));
            })
            .catch(() => setStartFailed(true))
            .finally(() => setStarting(false));
    };

    return (
        <form onSubmit={startConversation}>
            <Textarea
                value={content}
                onChange={(event) => setContent(event.target.value)}
                placeholder={t('chatbotPage.composerPlaceholder')}
                disabled={!chatEnabled || starting}
                rows={3}
                className="mb-3 resize-none"
                data-test="chatbot-composer"
                aria-label={t('chatbotPage.composerLabel')}
            />
            {startFailed ? (
                <p className="mb-2 text-sm text-destructive" data-test="chatbot-send-failed">
                    {t('chatbotPage.sendFailed')}
                </p>
            ) : null}
            <div className="mb-8 flex justify-end">
                <Button
                    type="submit"
                    size="sm"
                    disabled={!chatEnabled || starting || content.trim() === ''}
                    data-test="chatbot-compose-start"
                >
                    <Send aria-hidden />
                    {starting ? t('common.loading') : t('chatbotPage.start')}
                </Button>
            </div>
        </form>
    );
}
