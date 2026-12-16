import { MarkdownView } from '@/components/ui/markdown-view';
import { MessageSquare } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import type { MessageView } from '../show-types';

type ShowMessageProps = {
    message: MessageView;
};

/** One message bubble: its body, thinking line, tool pills, failure, usage. */
export function ShowMessage({ message }: ShowMessageProps) {
    const { t } = useTranslation();

    return (
        <div
            data-test="chatbot-message"
            data-role={message.role}
            data-status={message.status ?? undefined}
            className={
                message.role === 'user'
                    ? 'ml-auto max-w-[85%] rounded-2xl rounded-br-md bg-primary px-4 py-2.5 text-sm text-primary-foreground sm:max-w-[70%]'
                    : 'mr-auto max-w-[85%] rounded-2xl rounded-bl-md border bg-card px-4 py-2.5 text-sm sm:max-w-[80%]'
            }
        >
            {message.body === '' ? null : (
                <MarkdownView
                    value={message.body}
                    className={message.role === 'user' ? '[&_a]:text-inherit [&_code]:bg-background/40' : undefined}
                />
            )}
            {message.status === 'pending' ? (
                <p className="text-[13px] text-muted-foreground" data-test="chatbot-thinking">
                    {t('chatbotPage.thinking')}
                </p>
            ) : null}
            {message.toolCalls.length > 0 ? (
                <div className="mt-2 flex flex-wrap gap-1.5">
                    {message.toolCalls.map((call) => (
                        <span
                            key={call.callId}
                            data-test="chatbot-tool-pill"
                            data-ok={call.ok === null ? 'running' : call.ok ? 'true' : 'false'}
                            className="inline-flex items-center gap-1 rounded-full border bg-muted/60 px-2 py-0.5 text-xs text-muted-foreground"
                        >
                            <MessageSquare aria-hidden className="size-3" />
                            {call.summary ?? t('chatbotPage.toolRunning')}
                        </span>
                    ))}
                </div>
            ) : null}
            {message.status === 'failed' && message.error !== null ? (
                <div
                    data-test="chatbot-message-error"
                    role="alert"
                    className="mt-2 rounded-lg border border-destructive/30 bg-destructive/5 p-2"
                >
                    <p className="text-[13px] font-medium text-destructive">
                        {t('chatbotPage.errorBannerTitle')}
                    </p>
                    <p className="mt-0.5 text-[13px] text-muted-foreground">{message.error}</p>
                </div>
            ) : null}
            {message.status === 'complete' &&
            message.usage !== null &&
            typeof message.usage.total_tokens === 'number' ? (
                <p className="mt-2 text-xs text-muted-foreground" data-test="chatbot-usage">
                    {t('chatbotPage.usage', { tokens: message.usage.total_tokens })}
                </p>
            ) : null}
        </div>
    );
}
