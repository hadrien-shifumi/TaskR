<?php

return [

    // Maximum number of rows an export (tickets, time entries) may
    // contain; beyond, the export is refused and the user is invited
    // to narrow the filters.
    'export_max_rows' => 50_000,

    // Who may open this instance to other people: "private" (default) or
    // "public". A deployment setting like the feature switches below —
    // read through InstanceMode::current() on every request, never
    // cached in a worker. After a change, clear the config cache
    // (`php artisan config:clear`) when it is used.
    //
    // private: the sign-up page only serves the very first account, which
    // becomes the instance administrator; then accounts are created through
    // workspace invitations only, and only instance administrators may
    // create workspaces (web and agents alike).
    // public: anyone signs up (with a workspace) and may create workspaces.
    'instance_mode' => env('TASKR_INSTANCE_MODE', 'private'),

    // Instance-wide feature switches. They belong to the deployment
    // (the .env), never to a workspace: a flag decides whether a whole
    // section of the app is served, nothing here is per-tenant.
    'features' => [

        // Exposes the Chatbot section: the navigation item and the two
        // /chatbot pages. On by default since 2026-12-02 (hidden until
        // then, by the owner's decision of 2026-11-21): a deployment
        // turns it off with TASKR_FEATURE_CHAT=false, and the JSON chat
        // endpoints and the AI settings screen stay live either way.
        'chat' => (bool) env('TASKR_FEATURE_CHAT', true),

    ],

];
