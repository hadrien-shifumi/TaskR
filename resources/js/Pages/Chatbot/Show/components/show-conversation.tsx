import { subscribeToChatThread, type ChatSubscription } from '@/lib/chat-events';
import { useEffect, useState } from 'react';
import type { ChatMessage, ChatTurnIds, MessageView, ThreadItem } from '../show-types';
import { ShowComposer } from './show-composer';
import { ShowTranscript } from './show-transcript';

type ShowConversationProps = {
    thread: ThreadItem;
    initialMessages: ChatMessage[];
    chatEnabled: boolean;
};

/**
 * Owns the transcript state of one conversation: the messages written in
 * place by the thread's live stream, and the optimistic turn the composer
 * appends on its 202 response.
 */
export function ShowConversation({ thread, initialMessages, chatEnabled }: ShowConversationProps) {
    const [messages, setMessages] = useState<MessageView[]>(() =>
        initialMessages.map((message) => ({
            ...message,
            toolCalls: message.toolCalls ?? [],
        })),
    );
    const [connected, setConnected] = useState(false);

    useEffect(() => {
        if (!chatEnabled) {
            return;
        }

        let active = true;
        let subscription: ChatSubscription | null = null;

        const streamingThread = thread;

        void subscribeToChatThread(streamingThread.id, {
            onConnected: (connectedNow) => {
                if (active) {
                    setConnected(connectedNow);
                }
            },
            onChunk: (messageId, delta) => {
                setMessages((current) =>
                    current.map((message) =>
                        message.id === messageId ? { ...message, body: message.body + delta } : message,
                    ),
                );
            },
            onToolStarted: (messageId, callId, name) => {
                setMessages((current) =>
                    current.map((message) =>
                        message.id === messageId && !message.toolCalls.some((call) => call.callId === callId)
                            ? {
                                  ...message,
                                  toolCalls: [...message.toolCalls, { callId, name, ok: null, summary: null }],
                              }
                            : message,
                    ),
                );
            },
            onToolResult: (messageId, callId, _name, ok, summary) => {
                setMessages((current) =>
                    current.map((message) =>
                        message.id === messageId
                            ? {
                                  ...message,
                                  toolCalls: message.toolCalls.map((call) =>
                                      call.callId === callId ? { ...call, ok, summary } : call,
                                  ),
                              }
                            : message,
                    ),
                );
            },
            onDone: (messageId, body, usage) => {
                setMessages((current) =>
                    current.map((message) =>
                        message.id === messageId ? { ...message, body, status: 'complete', usage } : message,
                    ),
                );
            },
            onError: (messageId, error) => {
                setMessages((current) =>
                    current.map((message) =>
                        message.id === messageId ? { ...message, status: 'failed', error } : message,
                    ),
                );
            },
        }).then((opened) => {
            if (active) {
                subscription = opened;
            } else {
                opened.close();
            }
        });

        return () => {
            active = false;
            subscription?.close();
        };
    }, [chatEnabled, thread]);

    const appendTurn = (turn: ChatTurnIds, content: string) => {
        setMessages((current) => [
            ...current,
            {
                id: turn.userMessageId,
                threadId: thread.id,
                role: 'user',
                body: content,
                status: 'complete',
                error: null,
                toolCalls: [],
                usage: null,
                createdAt: null,
            },
            {
                id: turn.assistantMessageId,
                threadId: thread.id,
                role: 'assistant',
                body: '',
                status: 'pending',
                error: null,
                toolCalls: [],
                usage: null,
                createdAt: null,
            },
        ]);
    };

    const pending = messages.some((message) => message.status === 'pending');

    return (
        <>
            <ShowTranscript messages={messages} />
            <ShowComposer
                threadId={thread.id}
                chatEnabled={chatEnabled}
                pending={pending}
                connected={connected}
                onTurnSent={appendTurn}
            />
        </>
    );
}
