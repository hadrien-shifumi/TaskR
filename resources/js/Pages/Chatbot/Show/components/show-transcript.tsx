import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import type { MessageView } from '../show-types';
import { ShowMessage } from './show-message';

type ShowTranscriptProps = {
    messages: MessageView[];
};

/** The transcript: every message bubble, then the scroll sentinel. */
export function ShowTranscript({ messages }: ShowTranscriptProps) {
    const { t } = useTranslation();
    const transcriptEnd = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        transcriptEnd.current?.scrollIntoView({ block: 'end' });
    }, [messages.length]);

    return (
        <div
            className="flex flex-col gap-4"
            data-test="chatbot-transcript"
            aria-label={t('chatbotPage.transcriptAria')}
        >
            {messages.map((message) => (
                <ShowMessage key={message.id} message={message} />
            ))}
            <div ref={transcriptEnd} aria-hidden />
        </div>
    );
}
