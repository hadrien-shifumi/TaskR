<?php

use App\Actions\Comments\AddComment;
use App\Actions\Issues\CreateIssue;
use App\Actions\Knowledge\CreateKnowledgePage;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Mention;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Queue;

/**
 * A second full member of the workspace, the one being mentioned. They
 * join the project team: a mention only reaches someone who can see the
 * project, and the team line carries that access.
 */
function addMentionedMember(Workspace $workspace, string $name = 'Bob Martin'): User
{
    $member = User::factory()->create(['name' => $name]);

    Membership::create([
        'user_id' => $member->id,
        'workspace_id' => $workspace->id,
        'role' => 'member',
    ]);

    ProjectMember::create([
        'workspace_id' => $workspace->id,
        'project_id' => $workspace->projects()->firstOrFail()->id,
        'user_id' => $member->id,
        'role' => 'member',
    ]);

    return $member->refresh();
}

/**
 * An issue of the workspace, opened by the given account.
 */
function seedMentionIssue(Workspace $workspace, User $author, string $title = 'Page de profil'): string
{
    app(WorkspaceContext::class)->set($workspace);

    return CreateIssue::run($workspace, [
        'project_id' => $workspace->projects()->firstOrFail()->id,
        'title' => $title,
    ])->id;
}

it('test_textarea_autocomplete_inserts_user_reference_by_surname_search', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace, 'Bob Martin');
    $issueId = seedMentionIssue($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    // The surname alone finds the member: any word of the name matches.
    $page->fill('[data-test="comment-body"]', '@Mar');
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    // Picking the option writes the unified taskr:// reference followed by
    // a space, and the menu stays closed — the caret sits right after.
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    $page->assertValue('[data-test="comment-body"]', '[@Bob Martin](taskr://user/'.$member->handle.') ')
        ->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->assertNoSmoke();
});

it('test_mention_autocomplete_filters_by_last_name_and_strips_accents', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace, 'José García');
    $issueId = seedMentionIssue($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    // Typing only the family name's prefix finds the member: a word of
    // the name matches, not just the full string or the handle.
    $page->fill('[data-test="comment-body"]', '@gar');
    $page->assertVisible('[data-test="mention-autocomplete"]');
    $page->assertVisible('[data-test="mention-option"][data-handle="'.$member->handle.'"]');

    // Accents are stripped on both sides: typing "jose" finds "José".
    $page->fill('[data-test="comment-body"]', '@jose');
    $page->assertVisible('[data-test="mention-option"][data-handle="'.$member->handle.'"]');

    // A fragment matching nothing hides the list.
    $page->fill('[data-test="comment-body"]', '@zzz');
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->assertNoSmoke();
});

it('test_posting_comment_creates_comment_mention', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace);
    $issueId = seedMentionIssue($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    $page->fill('[data-test="comment-body"]', '@'.$member->handle.' peux-tu relire ?')
        ->click('[data-test="comment-submit"]')
        ->waitForEvent('networkidle');

    $page->assertSee('peux-tu relire ?');

    app(WorkspaceContext::class)->set($workspace);
    $mention = Mention::query()
        ->where('user_id', $member->id)
        ->firstOrFail();

    // A polymorphic row: the comment is addressed by its alias and its id.
    expect($mention->workspace_id)->toBe($workspace->id)
        ->and($mention->read_at)->toBeNull()
        ->and($mention->mentionable_type)->toBe('comment');

    $comment = Comment::query()->findOrFail($mention->mentionable_id);

    expect($comment->issue_id)->toBe($issueId)
        ->and($comment->author_id)->toBe($owner->id);

    $page->assertNoSmoke();
});

it('test_mentioned_member_sees_sidebar_badge_and_unread_mentions_page', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace);
    $issueId = seedMentionIssue($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    $page->fill('[data-test="comment-body"]', '@'.$member->handle.' peux-tu relire ?')
        ->click('[data-test="comment-submit"]');
    // The comment shows up in the thread once its round-trip has landed —
    // `networkidle` resolves instantly on an already-loaded document, so the
    // retried assertion is what actually waits before leaving the page.
    $page->assertSee('peux-tu relire ?');

    // The badge is computed per Inertia visit: switching account and
    // navigating is enough, no real-time wait involved.
    $this->actingAs($member);
    $page = visit('/');
    app(WorkspaceContext::class)->set($workspace);

    $page->assertVisible('[data-test="mentions-badge"]')
        ->assertSeeIn('[data-test="mentions-badge"]', '1');

    $page->navigate('/mentions');

    $page->assertPresent('[data-test="mentions-list"]')
        ->assertCount('[data-test="mention-row"]', 1)
        ->assertVisible('[data-test="mention-unread-badge"]')
        ->assertSee('Page de profil')
        ->assertSee('peux-tu relire ?');

    $page->assertNoSmoke();
});

it('test_mark_mention_read_and_read_all', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace);
    $firstIssue = seedMentionIssue($workspace, $owner, 'Page de profil');
    $secondIssue = seedMentionIssue($workspace, $owner, 'Facturation');

    $this->actingAs($owner);
    $page = visit('/issues/'.$firstIssue);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    $page->fill('[data-test="comment-body"]', '@'.$member->handle.' premier ping')
        ->click('[data-test="comment-submit"]');
    // Each comment must be stored before the page is left: navigating away
    // would cancel the pending request.
    $page->assertSee('premier ping');

    $page->navigate('/issues/'.$secondIssue);

    // Same fold on the second fiche.
    $page->click('[data-test="comments-accordion-trigger"]');

    $page->fill('[data-test="comment-body"]', '@'.$member->handle.' second ping')
        ->click('[data-test="comment-submit"]');
    $page->assertSee('second ping');

    $this->actingAs($member);
    $page = visit('/mentions');

    $page->assertCount('[data-test="mention-row"]', 2)
        ->assertCount('[data-test="mention-unread-badge"]', 2);

    // Opening a row marks it read server-side and lands on its issue.
    $page->click('[data-test="mention-row"]:has-text("premier ping")')
        ->waitForEvent('networkidle');

    $page->assertSee('premier ping');

    $page->navigate('/mentions');
    $page->assertCount('[data-test="mention-row"]', 2)
        ->assertCount('[data-test="mention-unread-badge"]', 1);

    app(WorkspaceContext::class)->set($workspace);
    expect(Mention::query()->where('user_id', $member->id)->whereNull('read_at')->count())->toBe(1);

    // Read all clears the remaining unread mention and the sidebar badge.
    $page->click('[data-test="mentions-read-all"]')
        ->waitForEvent('networkidle');

    $page->assertNotPresent('[data-test="mention-unread-badge"]')
        ->assertNotPresent('[data-test="mentions-read-all"]')
        ->assertNotPresent('[data-test="mentions-badge"]');

    app(WorkspaceContext::class)->set($workspace);
    expect(Mention::query()->where('user_id', $member->id)->whereNull('read_at')->count())->toBe(0);

    $page->assertNoSmoke();
});

it('test_unknown_handle_creates_no_mention', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace);
    $issueId = seedMentionIssue($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);

    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    $page->fill('[data-test="comment-body"]', '@nobody coucou')
        ->click('[data-test="comment-submit"]')
        ->waitForEvent('networkidle');

    $page->assertSee('coucou');

    app(WorkspaceContext::class)->set($workspace);
    expect(Mention::query()->count())->toBe(0)
        ->and($workspace->issues()->findOrFail($issueId)->comments()->count())->toBe(1);

    $page->assertNoSmoke();
});

it('test_mentions_page_shows_every_source_and_opens_the_page_it_was_written_on', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $member = addMentionedMember($workspace);

    // A mention on each of the three sources, written by the owner: an
    // issue description, a knowledge page and a comment.
    app(WorkspaceContext::class)->set($workspace);
    Queue::fake();
    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Page de profil',
        'description' => '@'.$member->handle.' regarde le ticket.',
    ], $owner);
    $charte = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Charte graphique',
        'body' => '@'.$member->handle.' lis la page.',
        'project_id' => $project->id,
    ]);
    AddComment::run($issue, $owner, '@'.$member->handle.' relis le commentaire.');

    $this->actingAs($member);
    $page = visit('/mentions');

    // One row per source, each carrying where the mention was written.
    $page->assertCount('[data-test="mention-row"][data-source="comment"]', 1)
        ->assertCount('[data-test="mention-row"][data-source="issue"]', 1)
        ->assertCount('[data-test="mention-row"][data-source="knowledge_page"]', 1)
        ->assertCount('[data-test="mention-source-icon"]', 3)
        ->assertSee('Charte graphique')
        ->assertSee('regarde le ticket.')
        ->assertSee('relis le commentaire.')
        ->assertSee('lis la page.');

    // Opening a row marks it read server-side and lands on its source.
    $page->click('[data-test="mention-row"][data-source="knowledge_page"]')
        ->waitForEvent('networkidle');

    $page->assertPathIs('/knowledge/'.$charte->id);

    $page->assertNoSmoke();
});
