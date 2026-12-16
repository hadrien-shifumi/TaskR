/** One tool call the assistant made during its turn. */
export type ToolCallView = { callId: string; name: string; ok: boolean | null; summary: string | null };

/** A conversation message as the server serializes it. */
export type ChatMessage = {
    id: string;
    threadId: string;
    role: 'user' | 'assistant';
    body: string;
    status: 'pending' | 'complete' | 'failed' | null;
    error: string | null;
    toolCalls: ToolCallView[] | null;
    usage: Record<string, number> | null;
    createdAt: string | null;
};

/** A message in the transcript: its tool calls normalized to an array. */
export type MessageView = Omit<ChatMessage, 'toolCalls'> & { toolCalls: ToolCallView[] };

/** One conversation of the section's list. */
export interface ThreadItem {
    id: string;
    title: string | null;
    createdAt: string | null;
}

/** Inertia props of the conversation page. */
export type PageProps = {
    thread: ThreadItem;
    messages: ChatMessage[];
    /** Whether a chat provider is configured for the workspace. */
    chatEnabled: boolean;
};

/** The two messages one sent turn creates: the user's and its reply. */
export type ChatTurnIds = { userMessageId: string; assistantMessageId: string };
