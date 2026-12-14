<?php

use App\Actions\Issues\CreateIssue;
use App\Models\Workspace;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * A Crockford-valid ULID used as a knowledge-page identifier: the renderer
 * never checks that the target exists (a stored reference survives renames
 * and deletions), only that the identifier is well-formed.
 */
const KNOWLEDGE_ULID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/**
 * An issue of the given project, opened by its owner: the surface every
 * scenario posts a markdown comment on.
 */
function seedReferenceIssue(Workspace $workspace, string $projectId): string
{
    return CreateIssue::run($workspace, [
        'project_id' => $projectId,
        'title' => 'Références inline',
    ])->id;
}

/**
 * Posts a one-line markdown comment on the issue page and returns the page
 * once the comment thread has re-rendered. `$marker` is a word of the body
 * used to await the round-trip.
 *
 * @param  PendingAwaitablePage  $page
 */
function postReferenceComment($page, string $body, string $marker): mixed
{
    // The comments accordion folds by default: open it to reach the box.
    $page->click('[data-test="comments-accordion-trigger"]');

    $page->fill('[data-test="comment-body"]', $body)
        ->click('[data-test="comment-submit"]');

    // The thread shows up once its round-trip has landed.
    $page->assertSee($marker);

    return $page;
}

it('test_markdown_view_renders_issue_and_knowledge_taskr_links_as_internal_primary_links', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $issueId = seedReferenceIssue($workspace, $project->id);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);
    postReferenceComment(
        $page,
        'Voir [#Page de profil](taskr://issue/'.$issueId.') et [_Doc](taskr://knowledge/'.KNOWLEDGE_ULID.').',
        'Voir',
    );

    $page->assertVisible('[data-test="comment-clamp"] [data-test="ref-issue"]')
        ->assertSeeIn('[data-test="ref-issue"]', '#Page de profil')
        ->assertAttributeContains('[data-test="ref-issue"]', 'href', '/issues/'.$issueId)
        ->assertAttributeDoesntContain('[data-test="ref-issue"]', 'target', '_blank')
        ->assertAttributeContains('[data-test="ref-issue"]', 'class', 'font-semibold')
        ->assertAttributeContains('[data-test="ref-issue"]', 'class', 'text-primary')
        ->assertAttributeContains('[data-test="ref-issue"]', 'class', 'bg-primary/10')
        ->assertVisible('[data-test="comment-clamp"] [data-test="ref-knowledge"]')
        ->assertSeeIn('[data-test="ref-knowledge"]', '_Doc')
        ->assertAttributeContains('[data-test="ref-knowledge"]', 'href', '/knowledge/'.KNOWLEDGE_ULID)
        ->assertAttributeDoesntContain('[data-test="ref-knowledge"]', 'target', '_blank');

    $page->assertNoSmoke();
});

it('test_markdown_view_renders_user_and_project_references_as_non_clickable_primary_spans', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $issueId = seedReferenceIssue($workspace, $project->id);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);
    postReferenceComment(
        $page,
        '[@Camille](taskr://user/'.$owner->handle.') [@Site](taskr://project/'.$project->handle.')'
        .' ping @'.$owner->handle.', mail foo@example.com et code `@'.$owner->handle.'` ici.',
        'ping',
    );

    // Three mentions only: the explicit user and project references and the
    // bare handle. The e-mail address and the inline code stay untouched.
    $page->assertCount('[data-test="comment-clamp"] [data-test="ref-mention"]', 3)
        ->assertNotPresent('a[data-test="ref-mention"]')
        ->assertSeeIn('[data-test="comment-clamp"] span[data-test="ref-mention"]:has-text("@Camille")', '@Camille')
        ->assertAttributeContains('[data-test="comment-clamp"] span[data-test="ref-mention"]:has-text("@Camille")', 'class', 'font-semibold')
        ->assertAttributeContains('[data-test="comment-clamp"] span[data-test="ref-mention"]:has-text("@Camille")', 'class', 'text-primary');

    $page->assertNoSmoke();
});

it('test_markdown_view_preserves_underscores_and_markdown_in_reference_labels', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $issueId = seedReferenceIssue($workspace, $project->id);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);
    postReferenceComment(
        $page,
        '[_Page_v1_final](taskr://knowledge/'.KNOWLEDGE_ULID.') et un mot en _italique_ ici.',
        'mot',
    );

    // The label is literal: no <em> inside the reference, the underscores
    // are shown as typed. Ordinary underscore emphasis outside stays.
    $page->assertSeeIn('[data-test="ref-knowledge"]', '_Page_v1_final')
        ->assertCount('[data-test="ref-knowledge"] em', 0)
        ->assertVisible('[data-test="comment-clamp"] em');

    $page->assertNoSmoke();
});

it('test_markdown_view_neutralizes_malformed_taskr_uris', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $issueId = seedReferenceIssue($workspace, $project->id);
    $this->actingAs($owner);

    $page = visit('/issues/'.$issueId);
    postReferenceComment(
        $page,
        '[PiègeA](taskr://issue/invalid) et [PiègeB](taskr://evil/foo) et [PiègeC](taskr://knowledge/short).',
        'PiègeA',
    );

    // The labels stay as plain text: no reference chip, no link at all.
    $page->assertSee('PiègeA')
        ->assertSee('PiègeB')
        ->assertSee('PiègeC')
        ->assertNotPresent('[data-test="ref-issue"]')
        ->assertNotPresent('[data-test="ref-knowledge"]')
        ->assertNotPresent('[data-test="ref-mention"]')
        ->assertNotPresent('[data-test="comment-clamp"] a');

    $page->assertNoSmoke();
});
