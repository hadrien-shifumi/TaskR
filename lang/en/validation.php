<?php

return [

    'issue' => [
        'parent_out_of_scope' => 'The parent issue is outside your project scope.',
        'project_out_of_scope' => 'This project is outside your project scope.',
        'blocker_out_of_scope' => 'A blocker issue is outside your project scope.',
        'knowledge_page_out_of_scope' => 'A knowledge page is outside your access scope.',
        'export_too_many' => 'The export is limited to :max tickets. Narrow the filters to reduce the volume.',
    ],

    'milestone' => [
        'target_date_before_start_date' => 'The target date must be after or equal to the start date.',
        'completed_before_start_date' => 'The completion date must be after or equal to the start date.',
        'parent_same_project' => 'The parent milestone must belong to the same project as the milestone.',
        'issue_same_project' => 'The milestone must belong to the same project as the issue.',
    ],

    'time_entry' => [
        'export_too_many' => 'The export is limited to :max time entries. Narrow the filters to reduce the volume.',
        'week_invalid' => 'The week must be a date in YYYY-MM-DD format.',
        'week_out_of_window' => 'The week must be the current one at the most recent, and at most eight weeks back.',
        'day_out_of_week' => 'This day does not belong to the submitted week.',
        'duplicate_cell' => 'A time entry already exists for this ticket on this day.',
    ],

    'timer' => [
        'issue_closed' => 'This issue is done or cancelled: the timer cannot start on it.',
        'already_running' => 'A timer is already running on this issue.',
        'stop_target_required' => 'Several timers are running: the one to stop must be designated.',
    ],

    'chat' => [
        'api_key_required' => 'An API key is required to test the assistant.',
        'probe_unreachable' => 'The assistant did not answer: :error',
    ],

    'embeddings' => [
        'api_key_required' => 'An API key is required to configure the provider.',
        'probe_unreachable' => 'The provider did not answer: :error',
        'dimension_mismatch' => 'The configured model ":model" produced :returned-dimension vectors while this instance stores :expected-dimension ones. Pick a model matching the storage dimension, or request it explicitly through the advanced dimension option.',
    ],

    'knowledge' => [
        'project_out_of_scope' => 'A knowledge page must stay attached to a project of your scope.',
        'parent_out_of_scope' => 'The parent page is outside your project scope.',
        'project_guest_read_only' => "A project's knowledge pages are reserved to its team's contributors: the Guest role cannot create or edit them.",
        'conflict_detected' => 'This page was modified by :editor while you were editing.',
        'export_empty' => 'This project holds no knowledge page yet: there is nothing to export.',
        'export_pages_empty' => 'Select at least one page to include in the PDF.',
        'export_pages_unknown' => 'At least one selected page is unknown, trashed or outside the project.',
        'export_pages_parent' => 'A sub-page cannot be exported without its parent page: select the concerned parent pages too.',
    ],

    'project_member' => [
        'single_owner' => 'A project can only have one owner.',
        'cannot_remove_owner' => 'The project owner cannot be removed from the roster.',
        'guest_cannot_own_project' => 'A guest cannot own a project.',
        'cannot_remove_last_guest_project' => 'A guest must keep at least one project: remove them from the workspace to revoke their access.',
    ],

    'password' => [
        'wrong_current' => 'The current password is incorrect.',
    ],

    'invitation' => [
        'guest_requires_projects' => 'A guest must be attached to at least one project.',
        'already_member' => 'This address already belongs to a member of the workspace.',
        'email_imposed' => 'The account is created with the address of the invitation: this address cannot replace it.',
        'account_exists' => 'An account already exists for this address. Log in to accept the invitation.',
    ],

    'member_scope' => [
        'members_only' => 'Only a member can carry a project perimeter: a guest is piloted through their project team, the owner has full access.',
    ],

    'attributes' => [
        'user_id' => 'member',
        'role' => 'role',
        'parent_id' => 'parent milestone',
        'milestone_id' => 'milestone',
    ],

];
