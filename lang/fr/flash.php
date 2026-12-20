<?php

return [

    'issue' => [
        'created' => 'Ticket créé.',
        'updated' => 'Ticket mis à jour.',
        'moved' => 'Ticket déplacé.',
        'deleted' => 'Ticket supprimé.',
        'archived' => 'Ticket archivé.',
        'unarchived' => 'Ticket restauré.',
    ],

    'milestone' => [
        'created' => 'Échéance créée.',
        'updated' => 'Échéance mise à jour.',
        'closed' => 'Échéance clôturée.',
        'deleted' => 'Échéance supprimée.',
    ],

    'label' => [
        'created' => 'Étiquette « :name » créée.',
    ],

    'status' => [
        'created' => 'Statut « :name » créé.',
        'updated' => 'Statuts mis à jour.',
        'deleted' => 'Statut supprimé.',
    ],

    'estimate' => [
        'updated' => 'Estimation mise à jour.',
    ],

    'time_entry' => [
        'added' => 'Saisie de temps ajoutée.',
        'updated' => 'Saisie de temps mise à jour.',
        'deleted' => 'Saisie de temps supprimée.',
        'week_stored' => 'Feuille de la semaine enregistrée.',
        'week_clamped' => 'La semaine demandée est hors de la fenêtre de 8 semaines — la semaine courante est affichée.',
    ],

    'timer' => [
        'started' => 'Chronomètre démarré.',
        'stop_proposal' => 'Chronomètre arrêté : vérifiez la saisie proposée avant de confirmer.',
        'guard_24h' => 'Ce chronomètre tourne depuis plus de 24 heures — vérifiez avant de valider.',
    ],

    'locale' => [
        'updated' => 'Langue mise à jour.',
    ],

    'workspace' => [
        'created' => 'Espace de travail « :name » créé.',
    ],

    'invitation' => [
        'created' => 'Invitation créée pour :email : :link',
        'resent' => 'Invitation renvoyée à :email : :link',
        'cancelled' => 'Invitation de :email annulée.',
        'email_mismatch' => 'Cette invitation était destinée à l\'adresse :email.',
    ],

    'member' => [
        'removed' => 'Membre :name retiré.',
        'scope_updated' => 'Périmètre de projets de :name mis à jour.',
        'role_updated' => 'Rôle de :name mis à jour.',
    ],

    'workspace' => [
        'ownership_transferred' => 'La propriété de l\'espace de travail a été transférée à :name.',
    ],

    'template' => [
        'created' => 'Gabarit « :name » créé.',
        'updated' => 'Gabarit mis à jour.',
        'deleted' => 'Gabarit supprimé.',
    ],

    'saved_view' => [
        'created' => 'Vue « :name » sauvegardée.',
        'updated' => 'Vue « :name » renommée.',
        'deleted' => 'Vue « :name » supprimée.',
    ],

    'notification_preferences' => [
        'updated' => 'Préférences de notification enregistrées.',
    ],

    'general_settings' => [
        'updated' => 'Réglages généraux enregistrés.',
    ],

    'embeddings' => [
        'updated' => 'Réglages IA enregistrés.',
        'reembed' => 'Re-vectorisation lancée pour :count page(s).',
    ],

    'token' => [
        'created' => "Jeton d'API créé.",
        'revoked' => "Jeton d'API révoqué.",
    ],

    'project' => [
        'created' => 'Projet « :name » créé.',
        'updated' => 'Projet « :name » mis à jour.',
        'archived' => 'Projet « :name » archivé.',
        'restored' => 'Projet « :name » restauré.',
        'deleted' => 'Projet supprimé.',
    ],

    'project_member' => [
        'created' => 'Membre ajouté au projet.',
        'updated' => 'Rôle du membre mis à jour.',
        'deleted' => 'Membre retiré du projet.',
    ],

    'comment' => [
        'added' => 'Commentaire ajouté.',
        'updated' => 'Commentaire mis à jour.',
        'deleted' => 'Commentaire supprimé.',
    ],

    'mention' => [
        'read' => 'Mention marquée comme lue.',
        'read_all' => 'Toutes les mentions ont été marquées comme lues.',
    ],

    'knowledge_export' => [
        'requested' => 'Export PDF demandé : il sera disponible dans quelques instants dans la liste des exports.',
        'already_running' => 'Un export PDF est déjà en cours pour ce projet.',
        'deleted' => 'Export PDF supprimé.',
    ],

    'page' => [
        'created' => 'Page « :title » créée.',
        'updated' => 'Page « :title » mise à jour.',
        'deleted' => 'Page supprimée.',
        'restored' => '« :title » a été restaurée depuis la corbeille.',
        'force_deleted' => 'La page a été définitivement supprimée.',
        'version_restored' => '« :title » a été restaurée à une version antérieure.',
        'moved' => '« :title » a été déplacée dans l\'arborescence.',
    ],

    'joined_workspace' => 'Vous avez rejoint :name.',

    'password' => [
        'reset_link_sent' => 'Si un compte existe pour cette adresse e-mail, un lien de réinitialisation vient d\'être envoyé. Il est valable une heure.',
        'reset_done' => 'Votre mot de passe a été mis à jour. Vous pouvez maintenant vous connecter avec votre nouveau mot de passe.',
        'updated' => 'Votre mot de passe a été mis à jour.',
    ],

];
