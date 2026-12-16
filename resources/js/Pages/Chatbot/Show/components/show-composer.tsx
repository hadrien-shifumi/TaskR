import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { postChatJson } from '@/lib/chat';
import { Send } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import type { ChatTurnIds } from '../show-types';

type ShowComposerProps = {
    threadId: string;
    chatEnabled: boolean;
    pending: boolean;
    connected: boolean;
    onTurnSent: (turn: ChatTurnIds, content: string) => void;
};

/** The turn composer: posts the message as JSON, then hands the turn back. */
export function ShowComposer({ threadId, chatEnabled, pending, connected, onTurnSent }: ShowComposerProps) {
    const { t } = useTranslation();
    const [content, setContent] = useState('');
    const [sending, setSending] = useState(false);
    const [sendFailed, setSendFailed] = useState(false);

    const submitMessage = (event: FormEvent) => {
        event.preventDefault();

        if (content.trim() === '' || sending) {
            return;
        }

        setSending(true);
        setSendFailed(false);

        void postChatJson<ChatTurnIds>(route('chat.threads.messages.store', threadId), { content })
            .then((turn) => {
                setContent('');
                onTurnSent(turn, content);
            })
            .catch(() => setSendFailed(true))
            .finally(() => setSending(false));
    };

    return (
        <form onSubmit={submitMessage} className="mt-6" data-test="chatbot-turn-composer">
            <Textarea
                value={content}
                onChange={(event) => setContent(event.target.value)}
                placeholder={t('chatbotPage.composerPlaceholder')}
                disabled={!chatEnabled || sending || pending}
                rows={3}
                className="mb-3 resize-none"
                data-test="chatbot-composer"
                aria-label={t('chatbotPage.composerLabel')}
            />
            {sendFailed ? (
                <p className="mb-2 text-sm text-destructive" data-test="chatbot-send-failed">
                    {t('chatbotPage.sendFailed')}
                </p>
            ) : null}
            {!connected && chatEnabled ? (
                <p className="mb-2 text-xs text-muted-foreground" data-test="chatbot-connection">
                    {t('chatbotPage.reconnecting')}
                </p>
            ) : null}
            <div className="flex justify-end">
                <Button
                    type="submit"
                    size="sm"
                    disabled={!chatEnabled || sending || pending || content.trim() === ''}
                    data-test="chatbot-send"
                >
                    <Send aria-hidden />
                    {sending ? t('common.loading') : t('chatbotPage.send')}
                </Button>
            </div>
        </form>
    );
}
