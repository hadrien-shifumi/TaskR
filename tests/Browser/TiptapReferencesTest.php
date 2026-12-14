<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Knowledge\CreateKnowledgePage;
use App\Models\KnowledgePage;
use App\Models\Membership;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Queue;

/**
 * Seeds the search surface for the TipTap inline reference scenarios: a member
 * ("Bob Martin"), an issue ("Webhook retry"), a standard knowledge page ("Base
 * de connaissance") and a knowledge page whose title carries underscores
 * ("Page_v1_final") to exercise lossless round-trip serialization.
 *
 * @return array{0: User, 1: Workspace, 2: User, 3: string, 4: string, 5: string}
 */
function seedTiptapReferencesWorkspace(): array
{
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    // Prevent synchronous embedding jobs from reaching the external provider.
    Queue::fake();

    $member = User::factory()->create(['name' => 'Bob Martin']);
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
    $member->refresh();

    $issueId = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Webhook retry',
    ])->id;

    $knowledgeId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Base de connaissance',
        'body' => 'Corps de la page.',
    ])->id;

    $underscoreKnowledgeId = CreateKnowledgePage::run($workspace, $owner, [
        'title' => 'Page_v1_final',
        'body' => 'Page avec underscores dans le titre.',
    ])->id;

    return [$owner, $workspace, $member, $issueId, $knowledgeId, $underscoreKnowledgeId];
}

it('test_tiptap_editor_autocompletes_user_issue_and_knowledge_references', function () {
    [$owner,, $member, $issueId, $knowledgeId] = seedTiptapReferencesWorkspace();
    $this->actingAs($owner);

    $page = visit('/knowledge/create');
    $page->assertVisible('.ProseMirror');

    // @ trigger: pick member by click -> inserts non-clickable primary chip + space.
    $page->click('.ProseMirror');
    $page->typeSlowly('.ProseMirror', 'Voir @Mar', delay: 10);
    $page->assertVisible('[data-test="mention-autocomplete"]')
        ->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertVisible('.ProseMirror span[data-test="editor-taskr-ref"][data-taskr-ref="user"][data-ref-id="'.$member->handle.'"]')
        ->assertSeeIn('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="user"]', '@Bob Martin')
        ->assertAttributeContains('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="user"]', 'class', 'font-semibold')
        ->assertAttributeContains('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="user"]', 'class', 'text-primary')
        ->assertAttributeContains('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="user"]', 'class', 'bg-primary/10')
        ->assertNotPresent('.ProseMirror a[data-test="editor-taskr-ref"]');

    // # trigger immediately after the trailing space: pick issue via Enter.
    $page->typeSlowly('.ProseMirror', '#Web', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="issue"][data-ref-id="'.$issueId.'"]');
    $page->keys('.ProseMirror', 'Enter');

    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertVisible('.ProseMirror span[data-test="editor-taskr-ref"][data-taskr-ref="issue"][data-ref-id="'.$issueId.'"]')
        ->assertSeeIn('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="issue"]', '#Webhook retry');

    // _ trigger immediately after the trailing space: pick knowledge via Tab.
    $page->typeSlowly('.ProseMirror', '_Base', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="knowledge"][data-ref-id="'.$knowledgeId.'"]');
    $page->keys('.ProseMirror', 'Tab');

    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertVisible('.ProseMirror span[data-test="editor-taskr-ref"][data-taskr-ref="knowledge"][data-ref-id="'.$knowledgeId.'"]')
        ->assertSeeIn('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="knowledge"]', '_Base de connaissance');

    // Inline code never opens the autocomplete menu either: with the code
    // mark toggled from the toolbar, the triggers typed stay literal.
    $page->keys('.ProseMirror', 'Enter');
    $page->click('button[aria-label="Inline code"]');
    $page->typeSlowly('.ProseMirror', '@Mar #Web _Base', delay: 10);
    $page->assertSeeIn('.ProseMirror code', '@Mar #Web _Base');
    // `#` and `_` suggestions only arrive after the debounce and the
    // fetch: a negative assertion means something once they could have.
    $page->wait(0.5);
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    // Same inside a code block. The toolbar button leaves the caret in
    // the paragraph after the block, so the block is clicked into first:
    // the positive check below proves the triggers are inside it.
    $page->keys('.ProseMirror', 'Enter');
    $page->click('button[aria-label="Code block"]');
    $page->click('.ProseMirror pre');
    $page->typeSlowly('.ProseMirror', '@Mar #Web _Base', delay: 10);
    $page->assertSeeIn('.ProseMirror pre', '@Mar #Web _Base');
    $page->wait(0.5);
    $page->assertNotPresent('[data-test="mention-autocomplete"]');

    $page->assertNoSmoke();
});

it('test_tiptap_editor_serializes_and_rehydrates_taskr_references_roundtrip', function () {
    [$owner, $workspace, $member, $issueId,, $underscoreKnowledgeId] = seedTiptapReferencesWorkspace();
    $this->actingAs($owner);

    $page = visit('/knowledge/create');
    $page->assertVisible('.ProseMirror');

    $page->fill('create-knowledge-title', 'Synthèse références');
    $page->click('.ProseMirror');

    // Insert @user, #issue and _knowledge (with underscores in its title).
    $page->typeSlowly('.ProseMirror', '@Mar', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    $page->typeSlowly('.ProseMirror', '#Web', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="issue"][data-ref-id="'.$issueId.'"]');
    $page->keys('.ProseMirror', 'Enter');

    $page->typeSlowly('.ProseMirror', '_Page', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="knowledge"][data-ref-id="'.$underscoreKnowledgeId.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="knowledge"][data-ref-id="'.$underscoreKnowledgeId.'"]');

    $page->typeSlowly('.ProseMirror', 'fin.', delay: 10);
    $page->click('button:has-text("Create")');

    $page->assertSee('Synthèse références')
        ->assertVisible('[data-test="ref-mention"]')
        ->assertVisible('[data-test="ref-issue"]')
        ->assertVisible('[data-test="ref-knowledge"]')
        ->assertSeeIn('[data-test="ref-knowledge"]', '_Page_v1_final');

    $expectedMarkdown = '[@Bob Martin](taskr://user/'.$member->handle.') '
        .'[#Webhook retry](taskr://issue/'.$issueId.') '
        .'[_Page_v1_final](taskr://knowledge/'.$underscoreKnowledgeId.') fin.';

    app(WorkspaceContext::class)->set($workspace);
    $savedPage = KnowledgePage::query()->where('title', 'Synthèse références')->firstOrFail();
    expect($savedPage->body)->toBe($expectedMarkdown);

    // Reopen the editor in Write mode: all 3 chips must rehydrate without turning
    // the underscores of `_Page_v1_final` into <em> italic formatting.
    $page->click('button:has-text("Edit")');
    $page->assertVisible('[data-test="knowledge-edit-form"] .ProseMirror')
        ->assertCount('.ProseMirror [data-test="editor-taskr-ref"]', 3)
        ->assertSeeIn('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="user"]', '@Bob Martin')
        ->assertSeeIn('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="issue"]', '#Webhook retry')
        ->assertSeeIn('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="knowledge"]', '_Page_v1_final')
        ->assertCount('.ProseMirror em', 0);

    // Switch to Split mode: both the TipTap editor and live MarkdownView preserve all chips.
    $page->click('[data-test="knowledge-edit-view-split"]');
    $page->assertVisible('.ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="knowledge"]')
        ->assertCount('.ProseMirror [data-test="editor-taskr-ref"]', 3)
        ->assertSeeIn('[data-test="knowledge-edit-form"] [data-test="ref-knowledge"]', '_Page_v1_final');

    // Re-save from Write mode and verify stored markdown is unchanged byte-for-byte.
    $page->click('[data-test="knowledge-edit-view-write"]');
    $page->assertCount('.ProseMirror [data-test="editor-taskr-ref"]', 3);
    $page->click('[data-test="edit-knowledge-save"]');
    $page->assertNotPresent('[data-test="knowledge-edit-form"]');

    app(WorkspaceContext::class)->set($workspace);
    expect($savedPage->refresh()->body)->toBe($expectedMarkdown);

    $page->assertNoSmoke();
});

it('test_tiptap_editor_preserves_headings_and_italic_syntax', function () {
    [$owner] = seedTiptapReferencesWorkspace();
    $this->actingAs($owner);

    $page = visit('/knowledge/create');
    $page->assertVisible('.ProseMirror');
    $page->click('.ProseMirror');

    // `# ` at line start keeps TipTap's Heading H1 input rule intact.
    $page->typeSlowly('.ProseMirror', '# Titre principal', delay: 10);
    $page->assertVisible('.ProseMirror h1')
        ->assertSeeIn('.ProseMirror h1', 'Titre principal')
        ->assertNotPresent('[data-test="mention-autocomplete"]');

    // `_italique_` converts to <em> italic and leaves the menu closed.
    $page->keys('.ProseMirror', 'Enter');
    $page->typeSlowly('.ProseMirror', 'Un mot _italique_ ici.', delay: 10);
    $page->assertVisible('.ProseMirror em')
        ->assertSeeIn('.ProseMirror em', 'italique')
        ->assertNotPresent('[data-test="mention-autocomplete"]');

    // Mid-word triggers (ASCII and Unicode) never open the autocomplete menu.
    $page->keys('.ProseMirror', 'Enter');
    $page->typeSlowly('.ProseMirror', 'snake_case foo@bar été_2026', delay: 10);
    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertSeeIn('.ProseMirror', 'snake_case foo@bar été_2026');

    $page->assertNoSmoke();
});

it('test_tiptap_autocomplete_escape_does_not_close_parent_dialog', function () {
    [$owner,, $member] = seedTiptapReferencesWorkspace();
    $this->actingAs($owner);

    $page = visit('/issues');
    $page->click('button:has-text("New issue")');
    $page->assertVisible('[data-slot="dialog-content"]')
        ->assertVisible('[data-test="issue-description"] .ProseMirror');

    // Open the autocomplete popover inside the modal's MarkdownEditor.
    $page->click('[data-test="issue-description"] .ProseMirror');
    $page->typeSlowly('[data-test="issue-description"] .ProseMirror', '@Mar', delay: 10);
    $page->assertVisible('[data-test="mention-autocomplete"]')
        ->assertVisible('[data-test="mention-option"][data-ref-type="user"][data-ref-id="'.$member->handle.'"]');

    // First Escape closes ONLY the popover; the parent dialog stays open.
    $page->keys('[data-test="issue-description"] .ProseMirror', 'Escape');
    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertVisible('[data-slot="dialog-content"]');

    // Second Escape closes the dialog normally.
    $page->keys('[data-test="issue-description"] .ProseMirror', 'Escape');
    $page->assertNotPresent('[data-slot="dialog-content"]');

    $page->assertNoSmoke();
});

it('test_tiptap_dialog_inserts_reference_by_click_and_persists_markdown', function () {
    [$owner, $workspace,, $issueId] = seedTiptapReferencesWorkspace();
    $this->actingAs($owner);

    $page = visit('/issues');
    $page->click('button:has-text("New issue")');
    $page->assertVisible('[data-slot="dialog-content"]')
        ->assertVisible('[data-test="issue-description"] .ProseMirror');

    // The create-issue dialog runs the editor in `fill` mode inside a
    // scrollable dialog body: a pointer click on a suggestion must reach
    // the option through the modal layer.
    $page->fill('#issue-title', 'Ticket avec référence');
    $page->click('[data-test="issue-description"] .ProseMirror');
    $page->typeSlowly('[data-test="issue-description"] .ProseMirror', '#Web', delay: 10);
    $page->assertVisible('[data-test="mention-option"][data-ref-type="issue"][data-ref-id="'.$issueId.'"]');
    $page->click('[data-test="mention-option"][data-ref-type="issue"]');

    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertVisible('[data-slot="dialog-content"]')
        ->assertVisible('[data-test="issue-description"] .ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="issue"][data-ref-id="'.$issueId.'"]')
        ->assertSeeIn('[data-test="issue-description"] [data-test="editor-taskr-ref"][data-taskr-ref="issue"]', '#Webhook retry');

    // Submitting the dialog persists the taskr:// markdown, and the issue
    // page renders the description as the same primary chip.
    $page->click('[data-test="form-dialog-submit"]');
    $page->assertNotPresent('[data-slot="dialog-content"]')
        ->assertVisible('[data-test="ref-issue"]')
        ->assertSeeIn('[data-test="ref-issue"]', '#Webhook retry');

    app(WorkspaceContext::class)->set($workspace);
    $issue = $workspace->issues()->where('title', 'Ticket avec référence')->firstOrFail();

    // The editor serializes the chip followed by a space; the request-level
    // string trimming drops that trailing space on the way to the database.
    expect($issue->description)->toBe('[#Webhook retry](taskr://issue/'.$issueId.')');

    $page->assertNoSmoke();
});

it('test_tiptap_dialog_autocomplete_list_stays_inside_the_dialog_body', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    // Eight other members: a bare "@" fills the suggestion list to its
    // cap, the tallest popover the editor ever shows, on the empty
    // (shortest) description of the create-issue dialog.
    for ($index = 1; $index <= 8; $index++) {
        $member = User::factory()->create(['name' => "Membre {$index}"]);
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
    }
    $this->actingAs($owner);

    $page = visit('/issues');
    $page->click('button:has-text("New issue")');
    $page->assertVisible('[data-test="issue-description"] .ProseMirror');

    $page->click('[data-test="issue-description"] .ProseMirror');
    $page->typeSlowly('[data-test="issue-description"] .ProseMirror', '@', delay: 10);
    $page->assertVisible('[data-test="mention-autocomplete"]');

    // The list fits inside the visible part of the dialog body: no
    // suggestion hides under the footer, whatever the editor height.
    $overflow = $page->script(<<<'JS'
        (() => {
            const list = document.querySelector('[data-test="mention-autocomplete"]').getBoundingClientRect();
            const body = document.querySelector('[data-test="form-dialog-body"]').getBoundingClientRect();
            return {
                options: document.querySelectorAll('[data-test="mention-option"]').length,
                belowBody: list.bottom - body.bottom,
                aboveBody: body.top - list.top,
                lastHandle: Array.from(document.querySelectorAll('[data-test="mention-option"]')).at(-1)?.getAttribute('data-ref-id') ?? null,
            };
        })()
    JS);

    expect($overflow['options'])->toBe(8)
        ->and($overflow['belowBody'])->toBeLessThanOrEqual(0.5)
        ->and($overflow['aboveBody'])->toBeLessThanOrEqual(0.5);

    // The keyboard still reaches the last suggestion when the list scrolls.
    $page->keys('[data-test="issue-description"] .ProseMirror', array_fill(0, 7, 'ArrowDown'));
    $page->keys('[data-test="issue-description"] .ProseMirror', 'Enter');

    $page->assertNotPresent('[data-test="mention-autocomplete"]')
        ->assertVisible('[data-test="issue-description"] .ProseMirror [data-test="editor-taskr-ref"][data-taskr-ref="user"][data-ref-id="'.$overflow['lastHandle'].'"]');

    $page->assertNoSmoke();
});
