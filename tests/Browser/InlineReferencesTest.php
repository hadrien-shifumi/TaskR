<?php

use App\Actions\Comments\AddComment;
use App\Actions\Issues\CreateIssue;
use App\Actions\Knowledge\CreateKnowledgePage;
use App\Actions\Projects\CreateProject;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Queue;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * One full journey surface: the owner's workspace with a project, a member
 * of the project team ("Bob Martin") to mention, a host issue to write on,
 * a target issue ("Webhook retry") and a knowledge page ("Base de
 * connaissance") to reference.
 *
 * @return array{0: User, 1: Workspace, 2: Project, 3: User, 4: string, 5: string, 6: string}
 */
function seedInlineReferencesJourney(): array
{
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);

    $member = addInlineReferencesMember($workspace, $project->id, 'Bob Martin');

    app(WorkspaceContext::class)->set($workspace);

    $hostId = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Fiche hôte',
    ])->id;

    $targetIssueId = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Webhook retry',
    ])->id;

    // The seeded page must not vectorize in-band: the queue is faked like
    // the knowledge suite does, the provider stays out of the scenario.
    Queue::fake();

    $knowledgeId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Base de connaissance',
        'body' => 'Corps de la page.',
        'project_id' => $project->id,
    ])->id;

    return [$owner, $workspace, $project, $member, $hostId, $targetIssueId, $knowledgeId];
}

/**
 * A second full member of the workspace, on the given project's team: the
 * one being mentioned. A mention only reaches someone who can see the
 * project, and the team line carries that access.
 */
function addInlineReferencesMember(Workspace $workspace, string $projectId, string $name): User
{
    $member = User::factory()->create(['name' => $name]);

    Membership::create([
        'user_id' => $member->id,
        'workspace_id' => $workspace->id,
        'role' => 'member',
    ]);

    ProjectMember::create([
        'workspace_id' => $workspace->id,
        'project_id' => $projectId,
        'user_id' => $member->id,
        'role' => 'member',
    ]);

    return $member->refresh();
}

/**
 * Opens the given issue page and its (folded by default) comments
 * accordion, ready for typing references.
 */
function openInlineReferencesCommentBox(string $issueId): PendingAwaitablePage
{
    $page = visit('/issues/'.$issueId);
    $page->click('[data-test="comments-accordion-trigger"]');

    return $page;
}

/**
 * Seeds the isolation surface: two projects of the workspace — "Site
 * vitrine" (A) and "Projet B" — with a searchable issue and knowledge page
 * on each, a transverse page, a member of project A only ("Nora Liste"),
 * and a workspace guest attached to project A ("Gus Invite").
 *
 * @return array{0: User, 1: Workspace, 2: string, 3: string, 4: string, 5: User, 6: User}
 */
function seedInlineReferencesIsolation(): array
{
    [$owner, $workspace, $projectA] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    $projectB = CreateProject::run($workspace, $owner, ['name' => 'Projet B']);

    // The seeded pages must not vectorize in-band: the queue is faked like
    // the knowledge suite does, the provider stays out of the scenario.
    Queue::fake();

    $hostId = CreateIssue::run($workspace, [
        'project_id' => $projectA->id,
        'title' => 'Fiche hôte',
    ])->id;

    $publicIssueId = CreateIssue::run($workspace, [
        'project_id' => $projectA->id,
        'title' => 'PublicA',
    ])->id;

    $secretIssueId = CreateIssue::run($workspace, [
        'project_id' => $projectB->id,
        'title' => 'SecretB',
    ])->id;

    $publicPageId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'DocPublicA',
        'body' => 'Page du projet A.',
        'project_id' => $projectA->id,
    ])->id;

    $secretPageId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'DocSecretB',
        'body' => 'Page du projet B.',
        'project_id' => $projectB->id,
    ])->id;

    $transversePageId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Transverse',
        'body' => 'Page transverse de l espace.',
    ])->id;

    // A member of project A only: project B stays out of their perimeter.
    $outsider = addInlineReferencesMember($workspace, $projectA->id, 'Nora Liste');

    // A workspace guest attached to project A: transverse pages stay out.
    $guest = User::factory()->create(['name' => 'Gus Invite']);
    Membership::create([
        'user_id' => $guest->id,
        'workspace_id' => $workspace->id,
        'role' => 'guest',
    ]);
    ProjectMember::create([
        'workspace_id' => $workspace->id,
        'project_id' => $projectA->id,
        'user_id' => $guest->id,
        'role' => 'member',
    ]);
    $guest->refresh();

    // The owner writes on project B — a comment, an issue description and a
    // page — and on a transverse page, each time mentioning the account
    // that must never receive it. Out-of-perimeter targets resolve to no
    // mention row at all.
    AddComment::run($workspace->issues()->findOrFail($secretIssueId), $owner, '@'.$outsider->handle.' un coup d œil');
    CreateIssue::run($workspace, [
        'project_id' => $projectB->id,
        'title' => 'Ticket B',
        'description' => '@'.$outsider->handle.' regarde ce ticket.',
    ], $owner);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Page B',
        'body' => '@'.$outsider->handle.' lis cette page.',
        'project_id' => $projectB->id,
    ]);
    CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Transverse avec mention',
        'body' => '@'.$guest->handle.' lis cette page transverse.',
    ]);

    return [$owner, $workspace, $hostId, $publicIssueId, $publicPageId, $outsider, $guest];
}

it('test_comment_inline_references_navigate_and_notify_mentioned_user', function () {
    [$owner, $workspace, , $member, $hostId, $targetIssueId, $knowledgeId] = seedInlineReferencesJourney();
    $this->actingAs($owner);

    $page = openInlineReferencesCommentBox($hostId);

    // The @ trigger searched by surname: picking the member writes the
    // unified taskr:// reference followed by a space.
    $page->typeSlowly('[data-test="comment-body"]', 'Relire @Mar', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    // The # trigger searched by title, then the _ trigger by page title.
    $page->typeSlowly('[data-test="comment-body"]', ' et suivre #Web', delay: 10);
    $page->waitForText('Webhook retry');
    $page->click('[data-test="mention-option"][data-ref-type="issue"]');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->typeSlowly('[data-test="comment-body"]', ' et lire _Base', delay: 10);
    $page->waitForText('Base de connaissance');
    $page->click('[data-test="mention-option"][data-ref-type="knowledge"]');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->click('[data-test="comment-submit"]');
    // The thread shows up once its round-trip has landed.
    $page->assertSee('et suivre');

    // One bold primary chip per kind: the mention is a span, the two
    // references are internal links.
    $page->assertVisible('[data-test="comment-clamp"] span[data-test="ref-mention"]')
        ->assertSeeIn('[data-test="ref-mention"]', '@Bob Martin')
        ->assertVisible('[data-test="comment-clamp"] a[data-test="ref-issue"]')
        ->assertSeeIn('[data-test="ref-issue"]', '#Webhook retry')
        ->assertVisible('[data-test="comment-clamp"] a[data-test="ref-knowledge"]')
        ->assertSeeIn('[data-test="ref-knowledge"]', '_Base de connaissance')
        ->assertNotPresent('a[data-test="ref-mention"]');

    // A real click on the issue reference lands on the target ticket.
    $page->click('[data-test="comment-clamp"] a[data-test="ref-issue"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues/'.$targetIssueId);

    // Back to the host ticket (the accordion folded again): a real click on
    // the knowledge reference lands on the target page.
    $page->navigate('/issues/'.$hostId);
    $page->click('[data-test="comments-accordion-trigger"]');
    $page->assertSee('et suivre');
    $page->click('[data-test="comment-clamp"] a[data-test="ref-knowledge"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/knowledge/'.$knowledgeId);

    // The mentioned member sees the sidebar badge, a readable excerpt
    // without the technical URI, and opening the row lands on the ticket.
    $this->actingAs($member);
    $page = visit('/');

    $page->assertVisible('[data-test="mentions-badge"]')
        ->assertSeeIn('[data-test="mentions-badge"]', '1');

    $page->navigate('/mentions');

    $page->assertVisible('[data-test="mention-row"][data-source="comment"]')
        ->assertSee('Fiche hôte')
        ->assertSee('et suivre')
        ->assertDontSee('taskr://');

    $page->click('[data-test="mention-row"][data-source="comment"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues/'.$hostId);

    $page->assertNoSmoke();
});

it('test_issue_description_inline_references_navigate_and_notify_mentioned_user', function () {
    [$owner, $workspace, $project, $bob, , $targetIssueId, $knowledgeId] = seedInlineReferencesJourney();
    $jose = addInlineReferencesMember($workspace, $project->id, 'José García');
    $this->actingAs($owner);

    // The ticket is created from the dialog, its description written in the
    // rich editor: a mention and a knowledge reference.
    $page = visit('/issues');
    $page->click('button:has-text("New issue")');
    $page->assertVisible('[data-slot="dialog-content"]');

    $page->fill('#issue-title', 'Ticket avec références');
    $page->click('[data-test="issue-description"] .ProseMirror');
    $page->typeSlowly('[data-test="issue-description"] .ProseMirror', 'Relire @Mar', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$bob->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$bob->handle.'"]');

    $page->typeSlowly('[data-test="issue-description"] .ProseMirror', ' et lire _Base', delay: 10);
    $page->waitForText('Base de connaissance');
    $page->click('[data-test="mention-option"][data-ref-type="knowledge"]');

    $page->click('[data-test="form-dialog-submit"]');
    $page->assertNotPresent('[data-slot="dialog-content"]');

    app(WorkspaceContext::class)->set($workspace);
    $createdIssueId = $workspace->issues()->where('title', 'Ticket avec références')->firstOrFail()->id;
    $page->assertPathIs('/issues/'.$createdIssueId);

    // Both chips of the creation render on the card, and a real click on
    // the knowledge reference lands on the target page.
    $page->assertVisible('span[data-test="ref-mention"]')
        ->assertVisible('a[data-test="ref-knowledge"]');
    $page->click('a[data-test="ref-knowledge"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/knowledge/'.$knowledgeId);

    // Back on the card, the inline description editor keeps the written
    // reference and adds an issue reference and a second mention.
    $page->navigate('/issues/'.$createdIssueId);
    $page->click('[data-test="description-edit"]');
    $page->fill('[data-test="description-edit-body"]', 'Relire [@Bob Martin](taskr://user/'.$bob->handle.') et suivre #Web');
    $page->waitForText('Webhook retry');
    $page->click('[data-test="mention-option"][data-ref-type="issue"]');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->typeSlowly('[data-test="description-edit-body"]', ' et ping @Jos', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$jose->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$jose->handle.'"]');

    $page->click('[data-test="description-edit-save"]');
    $page->assertVisible('span[data-test="ref-mention"]:has-text("@Bob Martin")')
        ->assertVisible('span[data-test="ref-mention"]:has-text("@José García")')
        ->assertVisible('a[data-test="ref-issue"]');

    // A real click on the new issue reference lands on the target ticket.
    $page->click('a[data-test="ref-issue"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues/'.$targetIssueId);

    // The second mentioned member is notified: badge, one issue-source row
    // with a readable excerpt, and opening the row lands on the card.
    $this->actingAs($jose);
    $page = visit('/');

    $page->assertVisible('[data-test="mentions-badge"]')
        ->assertSeeIn('[data-test="mentions-badge"]', '1');

    $page->navigate('/mentions');

    $page->assertCount('[data-test="mention-row"]', 1)
        ->assertVisible('[data-test="mention-row"][data-source="issue"]')
        ->assertSee('Ticket avec références')
        ->assertSee('et suivre')
        ->assertDontSee('taskr://');

    $page->click('[data-test="mention-row"][data-source="issue"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues/'.$createdIssueId);

    $page->assertNoSmoke();
});

it('test_knowledge_page_inline_references_navigate_and_notify_mentioned_user', function () {
    [$owner, $workspace, , $member, , $targetIssueId] = seedInlineReferencesJourney();
    $this->actingAs($owner);

    app(WorkspaceContext::class)->set($workspace);
    $otherPageId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Autre procédure',
        'body' => 'Une autre page du projet.',
        'project_id' => $workspace->projects()->firstOrFail()->id,
    ])->id;

    // The page is created in the rich editor: mention, issue and knowledge
    // references written through the three triggers.
    $page = visit('/knowledge/create');
    $page->assertVisible('.ProseMirror');

    $page->fill('create-knowledge-title', 'Synthèse équipe');
    $page->click('.ProseMirror');

    $page->typeSlowly('.ProseMirror', 'Voir @Mar', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    $page->typeSlowly('.ProseMirror', ', suivre #Web', delay: 10);
    $page->waitForText('Webhook retry');
    $page->keys('.ProseMirror', 'Enter');

    $page->typeSlowly('.ProseMirror', ' et lire _Autre', delay: 10);
    $page->waitForText('Autre procédure');
    $page->click('[data-test="mention-option"][data-ref-type="knowledge"]');

    $page->click('button:has-text("Create")');
    $page->assertSee('Synthèse équipe');

    app(WorkspaceContext::class)->set($workspace);
    $createdPageId = KnowledgePage::query()->where('title', 'Synthèse équipe')->firstOrFail()->id;

    // The rendered article carries the three bold primary chips.
    $page->assertVisible('span[data-test="ref-mention"]')
        ->assertSeeIn('span[data-test="ref-mention"]', '@Bob Martin')
        ->assertVisible('a[data-test="ref-issue"]')
        ->assertSeeIn('a[data-test="ref-issue"]', '#Webhook retry')
        ->assertVisible('a[data-test="ref-knowledge"]')
        ->assertSeeIn('a[data-test="ref-knowledge"]', '_Autre procédure');

    // A real click on the issue reference lands on the target ticket.
    $page->click('a[data-test="ref-issue"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues/'.$targetIssueId);

    // Back on the article, a real click on the knowledge reference lands on
    // the other page.
    $page->navigate('/knowledge/'.$createdPageId);
    $page->click('a[data-test="ref-knowledge"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/knowledge/'.$otherPageId);

    // The mentioned member is notified: badge, one knowledge-page row with
    // a readable excerpt, and opening the row lands on the article.
    $this->actingAs($member);
    $page = visit('/');

    $page->assertVisible('[data-test="mentions-badge"]')
        ->assertSeeIn('[data-test="mentions-badge"]', '1');

    $page->navigate('/mentions');

    $page->assertCount('[data-test="mention-row"]', 1)
        ->assertVisible('[data-test="mention-row"][data-source="knowledge_page"]')
        ->assertSee('Synthèse équipe')
        ->assertSee('et lire')
        ->assertDontSee('taskr://');

    $page->click('[data-test="mention-row"][data-source="knowledge_page"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/knowledge/'.$createdPageId);

    $page->assertNoSmoke();
});

it('test_inline_references_enforce_team_and_guest_isolation_in_browser', function () {
    [$owner, $workspace, $hostId, $publicIssueId, $publicPageId, $outsider, $guest] = seedInlineReferencesIsolation();

    // The member of project A only searches for project B's ticket and
    // page from a project A comment box: nothing opens. The positive checks
    // right after prove the search itself works.
    $this->actingAs($outsider);
    $page = openInlineReferencesCommentBox($hostId);

    $page->fill('[data-test="comment-body"]', 'Voir #SecretB');
    $page->wait(0.5);
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', 'Lire _DocSecretB');
    $page->wait(0.5);
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', 'Voir #PublicA');
    $page->waitForText('PublicA');
    $page->assertVisible('[data-test="mention-option"][data-ref-type="issue"][data-ref-id="'.$publicIssueId.'"]');

    $page->fill('[data-test="comment-body"]', 'Lire _DocPublicA');
    $page->waitForText('DocPublicA');
    $page->assertVisible('[data-test="mention-option"][data-ref-type="knowledge"][data-ref-id="'.$publicPageId.'"]');

    // The mentions written on project B and meant for that member produced
    // no notification at all: no badge, an empty mentions page.
    $page = visit('/');
    $page->assertNotPresent('[data-test="mentions-badge"]');

    $page->navigate('/mentions');
    $page->assertVisible('[data-test="mentions-empty"]');

    // The workspace guest searches for the transverse page from a project A
    // comment box: nothing opens — project A's own page still does.
    $this->actingAs($guest);
    $page = openInlineReferencesCommentBox($hostId);

    $page->fill('[data-test="comment-body"]', 'Lire _Transverse');
    $page->wait(0.5);
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->fill('[data-test="comment-body"]', 'Lire _DocPublicA');
    $page->waitForText('DocPublicA');
    $page->assertVisible('[data-test="mention-option"][data-ref-type="knowledge"][data-ref-id="'.$publicPageId.'"]');

    // The mention written on the transverse page and meant for the guest
    // produced no notification either.
    $page = visit('/');
    $page->assertNotPresent('[data-test="mentions-badge"]');

    $page->navigate('/mentions');
    $page->assertVisible('[data-test="mentions-empty"]');

    $page->assertNoSmoke();
});
