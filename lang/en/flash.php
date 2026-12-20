<?php

return [

    'issue' => [
        'created' => 'Issue created.',
        'updated' => 'Issue updated.',
        'moved' => 'Issue moved.',
        'deleted' => 'Issue deleted.',
        'archived' => 'Issue archived.',
        'unarchived' => 'Issue restored.',
    ],

    'milestone' => [
        'created' => 'Milestone created.',
        'updated' => 'Milestone updated.',
        'closed' => 'Milestone closed.',
        'deleted' => 'Milestone deleted.',
    ],

    'label' => [
        'created' => 'Label ":name" created.',
    ],

    'status' => [
        'created' => 'Status ":name" created.',
        'updated' => 'Statuses updated.',
        'deleted' => 'Status deleted.',
    ],

    'estimate' => [
        'updated' => 'Estimate updated.',
    ],

    'time_entry' => [
        'added' => 'Time entry added.',
        'updated' => 'Time entry updated.',
        'deleted' => 'Time entry deleted.',
        'week_stored' => 'Weekly timesheet saved.',
        'week_clamped' => 'The requested week sits outside the 8-week window — the current week is shown instead.',
    ],

    'timer' => [
        'started' => 'Timer started.',
        'stop_proposal' => 'Timer stopped: review the proposed entry before confirming.',
        'guard_24h' => 'This timer has been running for more than 24 hours — please double-check before validating.',
    ],

    'locale' => [
        'updated' => 'Locale updated.',
    ],

    'workspace' => [
        'created' => 'Workspace ":name" created.',
    ],

    'invitation' => [
        'created' => 'Invitation created for :email: :link',
        'resent' => 'Invitation resent for :email: :link',
        'cancelled' => 'Invitation for :email cancelled.',
        'email_mismatch' => 'This invitation was intended for the address :email.',
    ],

    'member' => [
        'removed' => 'Member :name removed.',
        'scope_updated' => 'Project perimeter of :name updated.',
        'role_updated' => 'Role of :name updated.',
    ],

    'workspace' => [
        'ownership_transferred' => 'Workspace ownership transferred to :name.',
    ],

    'template' => [
        'created' => 'Template ":name" created.',
        'updated' => 'Template updated.',
        'deleted' => 'Template deleted.',
    ],

    'saved_view' => [
        'created' => 'View ":name" saved.',
        'updated' => 'View ":name" renamed.',
        'deleted' => 'View ":name" deleted.',
    ],

    'notification_preferences' => [
        'updated' => 'Notification preferences saved.',
    ],

    'general_settings' => [
        'updated' => 'General settings saved.',
    ],

    'embeddings' => [
        'updated' => 'AI settings saved.',
        'reembed' => 'Re-vectorization launched for :count page(s).',
    ],

    'token' => [
        'created' => 'API token created.',
        'revoked' => 'API token revoked.',
    ],

    'project' => [
        'created' => 'Project ":name" created.',
        'updated' => 'Project ":name" updated.',
        'archived' => 'Project ":name" archived.',
        'restored' => 'Project ":name" restored.',
        'deleted' => 'Project deleted.',
        'issuesArchived' => ':count issues archived.',
    ],

    'project_member' => [
        'created' => 'Member added to the project.',
        'updated' => 'Member role updated.',
        'deleted' => 'Member removed from the project.',
    ],

    'comment' => [
        'added' => 'Comment added.',
        'updated' => 'Comment updated.',
        'deleted' => 'Comment deleted.',
    ],

    'mention' => [
        'read' => 'Mention marked as read.',
        'read_all' => 'All mentions marked as read.',
    ],

    'knowledge_export' => [
        'requested' => 'PDF export requested: it will be available shortly in the exports list.',
        'already_running' => 'A PDF export is already in progress for this project.',
        'deleted' => 'PDF export deleted.',
    ],

    'page' => [
        'created' => 'Page ":title" created.',
        'updated' => 'Page ":title" updated.',
        'deleted' => 'Page deleted.',
        'restored' => 'Page ":title" has been restored from the trash.',
        'force_deleted' => 'The page has been permanently deleted.',
        'version_restored' => '« :title » has been restored to a previous version.',
        'moved' => '« :title » has been moved in the tree.',
    ],

    'joined_workspace' => 'You joined :name.',

    'password' => [
        'reset_link_sent' => 'If an account exists for this e-mail address, a reset link has been sent. It is valid for one hour.',
        'reset_done' => 'Your password has been updated. You can now log in with your new password.',
        'updated' => 'Your password has been updated.',
    ],

];
