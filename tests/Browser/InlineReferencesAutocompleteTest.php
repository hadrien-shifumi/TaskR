<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Knowledge\CreateKnowledgePage;
use App\Models\Membership;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Queue;

/**
 * Seeds the search surface of the autocomplete scenarios: a target issue
 * ("Webhook retry"), a host issue to type on, a knowledge page ("Base de
 * connaissance") and a member with an accented name ("José García") — all
 * of the browser project.
 *
 * @return array{0: User, 1: Workspace, 2: string, 3: string, 4: string, 5: User}
 */
function seedInlineReferencesWorkspace(): array
{
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    // The seeded page must not vectorize in-band: the queue is faked like
    // the knowledge suite does, the provider stays out of the scenario.
    Queue::fake();

    $hostId = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Fiche hôte',
    ])->id;

    $issueId = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Webhook retry',
    ])->id;

    $knowledgeId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Base de connaissance',
        'body' => 'Corps de la page.',
    ])->id;

    // A member with an accented name, for the unicode query scenarios.
    $member = User::factory()->create(['name' => 'José García']);
    Membership::create([
        'user_id' => $member->id,
        'workspace_id' => $workspace->id,
        'role' => 'member',
    ]);
    ProjectMember::create([
        'workspace_id' => $workspace->id,
        'project_id' => $project->id,
        'user_id' => $member->id,
        'role' => 'member',
    ]);

    return [$owner, $workspace, $hostId, $issueId, $knowledgeId, $member];
}

/**
 * Opens the given issue page and its (folded by default) comments
 * accordion, ready for autocomplete typing.
 *
 * @param  string  $issueId  the host issue to type on
 * @return mixed the browser page
 */
function inlineReferencesCommentPage(string $issueId): mixed
{
    $page = visit('/issues/'.$issueId);
    $page->click('[data-test="comments-accordion-trigger"]');

    return $page;
}

it('test_textarea_autocomplete_inserts_issue_reference_by_title_and_id', function () {
    [$owner, $workspace, $hostId, $issueId] = seedInlineReferencesWorkspace();
    $this->actingAs($owner);

    $page = inlineReferencesCommentPage($hostId);

    // A title prefix opens the issue list; picking one writes the unified
    // taskr:// syntax followed by a space, and the menu closes.
    $page->fill('[data-test="comment-body"]', 'Voir #Web');
    $page->waitForText('Webhook retry');
    $page->click('[data-test="mention-option"][data-ref-type="issue"]');

    $page->assertValue('[data-test="comment-body"]', 'Voir [#Webhook retry](taskr://issue/'.$issueId.') ')
        ->assertNotPresent('[data-test="mention-autocomplete"]');

    // An identifier prefix finds the same ticket, and Enter picks the
    // active option exactly like a click does. The prefix is long enough
    // to stay unique: the two seeded issues share their timestamp part.
    $page->fill('[data-test="comment-body"]', 'Voir #'.substr($issueId, 0, 13));
    $page->waitForText('Webhook retry');
    $page->keys('[data-test="comment-body"]', 'Enter');

    $page->assertValue('[data-test="comment-body"]', 'Voir [#Webhook retry](taskr://issue/'.$issueId.') ');

    $page->assertNoSmoke();
});

it('test_textarea_autocomplete_inserts_knowledge_reference_by_title', function () {
    [$owner, $workspace, $hostId,, $knowledgeId] = seedInlineReferencesWorkspace();
    $this->actingAs($owner);

    $page = inlineReferencesCommentPage($hostId);

    // A knowledge title prefix lists the pages of the workspace; picking
    // one writes the unified taskr:// syntax followed by a space.
    $page->fill('[data-test="comment-body"]', 'Relire _Base');
    $page->waitForText('Base de connaissance');
    $page->click('[data-test="mention-option"][data-ref-type="knowledge"]');

    $page->assertValue('[data-test="comment-body"]', 'Relire [_Base de connaissance](taskr://knowledge/'.$knowledgeId.') ')
        ->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->assertNoSmoke();
});

it('test_textarea_autocomplete_ignores_mid_word_triggers', function () {
    [$owner, $workspace, $hostId] = seedInlineReferencesWorkspace();
    $this->actingAs($owner);

    $page = inlineReferencesCommentPage($hostId);

    // A trigger glued to a word never opens the menu: e-mail addresses,
    // snake_case identifiers and #fragment ids stay plain text.
    $page->fill('[data-test="comment-body"]', 'foo@bar');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', 'snake_case');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', 'abc#123');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    // Accented letters are word characters too: a trigger glued to an
    // accented word never opens the menu.
    $page->fill('[data-test="comment-body"]', 'été_2026');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', 'café@bar');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    // A fragment closed by a line break does not reopen: the caret sits
    // before the trailing newline, the menu stays shut.
    $page->fill('[data-test="comment-body"]', "@bob\n");
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    // The legit openings still work: right after "(", a space or a newline.
    $page->fill('[data-test="comment-body"]', '(voir @'.$owner->handle);
    $page->assertVisible('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', "Coucou\n_");
    $page->waitForText('Base de connaissance');
    $page->assertVisible('[data-test="mention-autocomplete"]');

    $page->assertNoSmoke();
});

it('test_textarea_autocomplete_supports_accented_queries_and_caps_query_length', function () {
    [$owner, $workspace, $hostId,,, $member] = seedInlineReferencesWorkspace();
    $this->actingAs($owner);

    $page = inlineReferencesCommentPage($hostId);

    // The @ query is unicode-aware: an accented first name keeps the menu
    // open and the unified reference is inserted as usual.
    $page->fill('[data-test="comment-body"]', 'Ping @José');
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    $page->assertValue('[data-test="comment-body"]', 'Ping [@José García](taskr://user/'.$member->handle.') ');

    // A query past the 60-character cap never opens the menu, even when
    // the exact title exists: nothing is searched, nothing is inserted.
    app(WorkspaceContext::class)->set($workspace);
    CreateIssue::run($workspace, [
        'project_id' => $workspace->projects()->firstOrFail()->id,
        'title' => 'Webhook retry des environnements de préproduction et de production',
    ]);

    $page->fill('[data-test="comment-body"]', 'Voir #Webhook retry des environnements de préproduction et de production');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->assertNoSmoke();
});

it('test_issue_description_inline_editor_supports_reference_autocomplete', function () {
    [$owner, $workspace, $hostId, $issueId] = seedInlineReferencesWorkspace();
    $this->actingAs($owner);

    $page = visit('/issues/'.$hostId);

    // The inline description editor is the same autocomplete surface, with
    // the same test hooks as the comment box.
    $page->click('[data-test="description-edit"]');
    $page->fill('[data-test="description-edit-body"]', 'Dépend de #Web');
    $page->waitForText('Webhook retry');
    $page->click('[data-test="mention-option"][data-ref-type="issue"]');
    $page->assertValue('[data-test="description-edit-body"]', 'Dépend de [#Webhook retry](taskr://issue/'.$issueId.') ');

    // The preview renders the primary chip like the comment preview does.
    $page->click('[data-test="description-preview"]');
    $page->assertVisible('[data-test="description-preview-view"] [data-test="ref-issue"]')
        ->assertSeeIn('[data-test="description-preview-view"] [data-test="ref-issue"]', '#Webhook retry');

    $page->assertNoSmoke();
});
