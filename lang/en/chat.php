<?php

/*
|--------------------------------------------------------------------------
| Chat (assistant) — backend strings
|--------------------------------------------------------------------------
|
| The instructions the assistant runs on, the displayable state of the
| chat V1: the error lines a turn reports on its thread (persisted on
| the assistant message and published on the private channel), and the
| labels the tools publish when a call starts. The stream fragments
| themselves come from the provider.
|
*/

return [

    // The system prompt of every provider call (ChatCompletionLoop).
    // Without it the model gets the raw key as its only instruction and,
    // tools at hand, explores until the turn's budget runs out.
    'system_prompt' => 'You are TaskR\'s assistant, inside one workspace the user is a member of. You only read: the tools available to you return what the user could see on their own screens, and nothing you do can create, change or delete anything.

Answer greetings, thanks, small talk and general knowledge questions directly, without any tool.

Call a tool only when the question is about this workspace — its projects, issues, comments or knowledge pages. Pick the narrowest tool for the question, and stop exploring as soon as you have what you need: never call a tool to re-check what an earlier call already answered, and never repeat a call with the same arguments. Your lookups are limited in number — when the data is not there, say so plainly instead of searching again.

Answer in the user\'s language, concisely, in Markdown. Name the issues, projects or pages you relied on. Never invent data you did not read, and say when something is outside what the tools can show.',

    'errors' => [
        // Without a chat provider configured for the workspace, the turn
        // cannot start: the assistant message settles failed and the
        // thread shows this line.
        'not_configured' => 'The assistant has no chat provider configured for this workspace. Ask the workspace owner to set one up in the AI settings.',
        // A provider failure (non-2xx, connection dead, mid-stream error).
        'provider_failed' => 'The assistant could not generate the reply. The chat provider refused the request — try again later.',
        // The turn's exploration budget ran out while the model kept
        // calling tools: the turn stops with an honest state.
        'exploration_exceeded' => 'The assistant stopped exploring after several lookups. Try a more direct question.',
        // Unexpected failure inside the turn (logged server-side).
        'unexpected' => 'The assistant hit an unexpected error. Try again later.',
    ],

    'tools' => [
        // The label published with every assistant tool call, keyed by
        // the tool's whitelist name (search_knowledge, list_issues…).
        'failed' => 'The tool call failed.',
        'unknown_tool' => 'The assistant tried to use an unavailable tool.',

        'search_knowledge' => 'Searching the knowledge base',
        'list_knowledge' => 'Browsing knowledge pages',
        'get_knowledge' => 'Reading a knowledge page',
        'list_projects' => 'Browsing projects',
        'list_issues' => 'Browsing issues',
        'get_issue' => 'Reading an issue',
        'list_comments' => 'Reading comments',
    ],

];
