<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\SetAssignees;
use App\Actions\Issues\SetIssueParent;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\ProjectMember;
use App\Models\Status;
use App\Models\User;
use App\Support\WorkspaceContext;

it('moves a card across columns by drag and drop', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);
    $backlog = $workspace->statuses()->where('name', 'Backlog')->firstOrFail();
    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Webhook retry',
        'status_id' => $backlog->id,
    ]);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    // Scenario "Déplacement d'une carte": the drop calls issues.move and the
    // board reflects the move after the response.
    $page->drag("[data-test=\"board-card-{$issue->id}\"]", '[data-test="board-column-done"]');

    $page->waitForText('Issue moved.');

    app(WorkspaceContext::class)->set($workspace);
    expect(
        Issue::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($issue->id)->first()->status_id
    )->toBe(
        Status::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('name', 'Done')->first()->id
    );

    $page->assertNoSmoke();
});

it('moves a card through the keyboard move-to menu', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);
    $backlog = $workspace->statuses()->where('name', 'Backlog')->firstOrFail();
    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Keyboard move',
        'status_id' => $backlog->id,
    ]);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    $page->click("[data-test=\"board-card-{$issue->id}\"] button:has-text(\"Move to\")");
    $page->click('[role="menuitem"]:has-text("In Progress")');

    $page->waitForText('Issue moved.');

    app(WorkspaceContext::class)->set($workspace);
    expect(
        Issue::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($issue->id)->first()->status_id
    )->toBe(
        Status::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('name', 'In Progress')->first()->id
    );
});

it('creates an issue in a column through its add button', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    // Maquette: each column header carries a contextual "+" (aria-label
    // "Add an issue in <status>") that opens the creation dialog with the
    // column status preselected and the project locked to this board.
    $page->click('[data-test="board-column-add-in_progress"]');
    $page->assertSee('New issue');
    $page->assertSeeIn('[data-test="board-issue-status"]', 'In Progress');

    $page->fill('board-issue-title', 'Added from column')
        ->click('button[type="submit"]');

    $page->waitForText('Issue created.');

    app(WorkspaceContext::class)->set($workspace);
    $issue = Issue::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->where('title', 'Added from column')
        ->firstOrFail();

    expect($issue->project_id)->toBe($project->id)
        ->and($issue->status_id)->toBe(
            Status::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('name', 'In Progress')->first()->id
        );

    $page->assertNoSmoke();
});

it('creates an issue with an estimate from the board dialog', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    $page->click('New issue')
        ->fill('board-issue-title', 'Estimated task')
        ->fill('board-issue-estimate', '6.5')
        ->click('button[type="submit"]');

    // The estimate is not part of issue creation: it rides the dedicated
    // route once the issue exists (creation redirects to the issue page).
    // Assert the rendered outcome rather than the flash banner: the banner
    // rides that second round-trip, and an Inertia partial reload processed
    // meanwhile swallows the one-shot flash. Being statement-level, this
    // assertion is auto-retried by the plugin until the estimate has
    // rendered.
    $page->assertSee('6h30');

    app(WorkspaceContext::class)->set($workspace);
    $issue = Issue::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->where('title', 'Estimated task')
        ->firstOrFail();

    expect($issue->project_id)->toBe($project->id)
        ->and($issue->status_id)->toBe(
            Status::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('name', 'Backlog')->first()->id
        )
        ->and((float) $issue->estimated_hours)->toBe(6.5);

    $page->assertNoSmoke();
});

it('groups the board into swimlanes by parent and shows the hierarchy on cards', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);
    $backlog = $workspace->statuses()->where('name', 'Backlog')->firstOrFail();
    $epic = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Checkout epic', 'status_id' => $backlog->id]);
    $child = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Payment form', 'status_id' => $backlog->id]);
    SetIssueParent::run($child, $epic->id);
    CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Lonely task', 'status_id' => $backlog->id]);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    // Flat board: the parent shows its children progress, the child names its parent.
    $page->assertSeeIn("[data-test=\"board-card-progress-{$epic->id}\"]", '0/1');
    $page->assertSeeIn("[data-test=\"board-card-parent-{$child->id}\"]", 'Checkout epic');
    $page->assertDontSee('Parents only');

    // Group by parent: one lane per root, the rest in "No parent".
    $page->click('[data-test="board-group-by"]');
    $page->click('[data-test="board-group-parent"]');

    $page->waitForText('No parent');

    // Lanes start collapsed: the header (root title + count) is visible but
    // the cards stay hidden until the lane is expanded.
    $page->assertSeeIn("[data-test=\"board-lane-{$epic->id}\"]", 'Checkout epic');
    $page->assertDontSeeIn("[data-test=\"board-lane-{$epic->id}\"]", 'Payment form');
    $page->assertDontSeeIn('[data-test="board-lane-__none__"]', 'Lonely task');

    // Expanding a lane reveals its cards, collapsing hides them again.
    $page->click("[data-test=\"board-lane-toggle-{$epic->id}\"]");
    $page->assertSeeIn("[data-test=\"board-lane-{$epic->id}\"]", 'Payment form');
    $page->click("[data-test=\"board-lane-toggle-{$epic->id}\"]");
    $page->assertDontSeeIn("[data-test=\"board-lane-{$epic->id}\"]", 'Payment form');

    // The "No parent" lane expands the same way.
    $page->click('[data-test="board-lane-toggle-__none__"]');
    $page->assertSeeIn('[data-test="board-lane-__none__"]', 'Lonely task');

    $page->assertNoSmoke();
});

it('remembers the expanded swimlanes across a full page reload', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);
    $backlog = $workspace->statuses()->where('name', 'Backlog')->firstOrFail();
    $epic = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Checkout epic', 'status_id' => $backlog->id]);
    $child = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Payment form', 'status_id' => $backlog->id]);
    SetIssueParent::run($child, $epic->id);
    CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Lonely task', 'status_id' => $backlog->id]);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    $page->click('[data-test="board-group-by"]');
    $page->click('[data-test="board-group-parent"]');
    $page->waitForText('No parent');

    // Expand the epic lane: the choice is written to localStorage.
    $page->click("[data-test=\"board-lane-toggle-{$epic->id}\"]");
    $page->assertSeeIn("[data-test=\"board-lane-{$epic->id}\"]", 'Payment form');

    // A full reload remounts the board; the URL keeps the "by parent"
    // grouping and the expanded lane is restored from localStorage.
    $page->refresh();
    $page->waitForText('No parent');
    $page->assertSeeIn("[data-test=\"board-lane-{$epic->id}\"]", 'Payment form');

    $page->assertNoSmoke();
});

it('shows the picked assignee name in the board assignee filter', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    $alice = User::factory()->create(['name' => 'Alice Moreau']);
    Membership::create([
        'user_id' => $alice->id,
        'workspace_id' => $workspace->id,
        'role' => 'member',
    ]);
    ProjectMember::create([
        'project_id' => $project->id,
        'user_id' => $alice->id,
        'role' => ProjectRole::Member->value,
    ]);

    $backlog = $workspace->statuses()->where('name', 'Backlog')->firstOrFail();
    $aliceIssue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Alice task',
        'status_id' => $backlog->id,
    ]);
    SetAssignees::run($aliceIssue, [$alice->id]);
    $ownerIssue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Owner task',
        'status_id' => $backlog->id,
    ]);
    SetAssignees::run($ownerIssue, [$owner->id]);

    $this->actingAs($owner);
    $page = visit("/projects/{$project->id}/board");

    // Regression: the trigger rendered the raw user id — Base UI's
    // Select.Value falls back to the value itself when SelectValue has no
    // children — instead of the member name.
    $page->click('@board-assignee-filter');
    $page->click('[role="option"]:has-text("Alice Moreau")');
    $page->assertQueryStringHas('assignee', (string) $alice->id);
    $page->assertSeeIn('@board-assignee-filter', 'Alice Moreau');
    $page->assertSee('Alice task');
    $page->assertDontSee('Owner task');

    // The "Me" entry carries its own label, not the id either.
    $page->click('@board-assignee-filter');
    $page->click('[data-test="board-filter-me"]');
    $page->assertSeeIn('@board-assignee-filter', 'Me');
    $page->assertSee('Owner task');
    $page->assertDontSee('Alice task');

    // Back to all: the param clears and the trigger shows the all label.
    $page->click('@board-assignee-filter');
    $page->click('[role="option"]:has-text("All assignees")');
    $page->assertQueryStringMissing('assignee');
    $page->assertSeeIn('@board-assignee-filter', 'All assignees');

    // A shared URL restores the name, not the id.
    $page = visit("/projects/{$project->id}/board?assignee=".$alice->id);
    $page->assertSeeIn('@board-assignee-filter', 'Alice Moreau');

    $page->assertNoSmoke();
});

it('shows the translated priority label in the board create dialog', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $owner->update(['locale' => 'fr']);
    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/board");

    // French UI: the priority trigger shows the translated label — Base UI's
    // Select.Value would otherwise render the raw value key ("none").
    $page->click('Nouveau ticket');
    $page->assertSeeIn('#board-issue-priority', 'aucune');

    $page->assertNoSmoke();
});
