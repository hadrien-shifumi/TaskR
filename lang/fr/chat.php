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
    'system_prompt' => "Tu es l'assistant de TaskR, dans un espace de travail dont l'utilisateur est membre. Tu ne fais que lire : les outils à ta disposition renvoient ce que l'utilisateur pourrait voir sur ses propres écrans, et rien de ce que tu fais ne peut créer, modifier ni supprimer quoi que ce soit.

Réponds directement, sans aucun outil, aux salutations, remerciements, conversations anodines et questions de culture générale.

N'appelle un outil que lorsque la question porte sur cet espace de travail — ses projets, tickets, commentaires ou pages de connaissances. Choisis l'outil le plus précis pour la question, et arrête-toi d'explorer dès que tu as ce qu'il faut : n'appelle jamais un outil pour revérifier ce qu'un appel précédent a déjà répondu, et ne répète jamais un appel avec les mêmes arguments. Tes recherches sont limitées en nombre — quand les données ne s'y trouvent pas, dis-le clairement au lieu de chercher encore.

Réponds dans la langue de l'utilisateur, de façon concise, en Markdown. Nomme les tickets, projets ou pages sur lesquels tu t'appuies. N'invente jamais une donnée que tu n'as pas lue, et signale ce qui échappe à ce que les outils peuvent montrer.",

    'errors' => [
        // Without a chat provider configured for the workspace, the turn
        // cannot start: the assistant message settles failed and the
        // thread shows this line.
        'not_configured' => "L'assistant n'a pas de fournisseur de chat configuré pour cet espace de travail. Demande au propriétaire de le configurer dans les réglages d'IA.",
        // A provider failure (non-2xx, connection dead, mid-stream error).
        'provider_failed' => "L'assistant n'a pas pu générer la réponse. Le fournisseur de chat a refusé la demande — réessaie plus tard.",
        // The turn's exploration budget ran out while the model kept
        // calling tools: the turn stops with an honest state.
        'exploration_exceeded' => "L'assistant a interrompu son exploration après plusieurs recherches. Réessaie avec une question plus directe.",
        // Unexpected failure inside the turn (logged server-side).
        'unexpected' => "L'assistant a rencontré une erreur inattendue. Réessaie plus tard.",
    ],

    'tools' => [
        // The label published with every assistant tool call, keyed by
        // the tool's whitelist name (search_knowledge, list_issues…).
        'failed' => "L'appel d'outil a échoué.",
        'unknown_tool' => "L'assistant a tenté d'utiliser un outil indisponible.",

        'search_knowledge' => 'Recherche dans la base de connaissances',
        'list_knowledge' => 'Parcours des pages de connaissances',
        'get_knowledge' => "Lecture d'une page de connaissances",
        'list_projects' => 'Parcours des projets',
        'list_issues' => 'Parcours des tickets',
        'get_issue' => "Lecture d'un ticket",
        'list_comments' => 'Lecture des commentaires',
    ],

];
