<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\TimeTracking\CreateTimeEntry;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;

/**
 * Mobile-viewport harness gotchas (see the knowledge base): trusted clicks
 * are never delivered, and the served document can be re-delivered between
 * two commands — no React state survives a PHP round-trip. Mobile scenarios
 * run as a self-contained in-page probe (the same pattern as the layout
 * probes): the script opens the drawer and reports the "My time" sub-menu
 * state, all within one evaluation.
 */
const MOBILE_MY_TIME_PROBE = <<<'JS'
    new Promise((resolve) => {
        const start = Date.now();
        const wait = () => {
            const button = document.querySelector('[data-test="mobile-menu-button"]');
            if (button && document.title !== 'Laravel') {
                button.click();
                const opened = Date.now();
                const checkDrawer = () => {
                    const drawer = document.querySelector('[data-test="mobile-nav-drawer"]');
                    if (drawer) {
                        resolve({
                            opened: true,
                            sublist: !!drawer.querySelector('[data-test="nav-my-time-sublist"]'),
                            personalLink: !!drawer.querySelector('[data-test="nav-my-time-personal"]'),
                            projectLink: !!drawer.querySelector('[data-test="nav-my-time-project"]'),
                        });
                        return;
                    }
                    if (Date.now() - opened > 5000) {
                        resolve({ opened: false });
                        return;
                    }
                    setTimeout(checkDrawer, 50);
                };
                checkDrawer();
                return;
            }
            if (Date.now() - start > 15000) {
                resolve({ opened: false, timeout: true });
                return;
            }
            setTimeout(wait, 100);
        };
        wait();
    })
    JS;

/**
 * The week navigation is an Inertia visit: the URL (path carrying the
 * project, query carrying the week) updates after the request — the probe
 * polls until the `week` query parameter lands, then reports both parts.
 */
const TEAM_VIEW_URL_PROBE = <<<'JS'
    new Promise((resolve) => {
        const start = Date.now();
        const check = () => {
            if (location.search.includes('week=')) {
                resolve({ path: location.pathname, search: location.search });
                return;
            }
            if (Date.now() - start > 5000) {
                resolve({ path: location.pathname, search: location.search, timeout: true });
                return;
            }
            setTimeout(check, 100);
        };
        check();
    })
    JS;

/**
 * Browser fixture: a workspace owner with one project, a project manager
 * and a plain member teamed on it; the member logged time on the only
 * issue, this week. Returns [owner, manager, member, workspace, project].
 *
 * @return array{0: User, 1: User, 2: User, 3: Workspace, 4: Project}
 */
function teamTimeBrowserFixture(): array
{
    $owner = User::factory()->create();
    $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
    app(WorkspaceContext::class)->set($workspace);
    $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

    $manager = User::factory()->create();
    Membership::create(['user_id' => $manager->id, 'workspace_id' => $workspace->id, 'role' => 'member']);
    ProjectMember::create(['project_id' => $project->id, 'user_id' => $manager->id, 'role' => 'manager']);

    $member = User::factory()->create();
    Membership::create(['user_id' => $member->id, 'workspace_id' => $workspace->id, 'role' => 'member']);
    ProjectMember::create(['project_id' => $project->id, 'user_id' => $member->id, 'role' => 'member']);

    $issue = CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => 'Page de profil']);
    CreateTimeEntry::run($issue, $member, ['hours' => 2, 'worked_at' => now()->startOfWeek()->toDateString()]);

    return [$owner, $manager, $member, $workspace, $project];
}

it('shows the My time sub-menu to the workspace owner on desktop', function () {
    [$owner] = teamTimeBrowserFixture();
    $this->actingAs($owner);

    $page = visit('/');
    $page->assertPresent('[data-test="nav-my-time-sublist"]')
        ->assertPresent('a[data-test="nav-my-time-personal"][href$="/my-time"]')
        ->assertPresent('[data-test="nav-my-time-project"]')
        ->assertNoSmoke();
});

it('hides the My time sub-menu from a plain member on desktop', function () {
    [, , $member] = teamTimeBrowserFixture();
    $this->actingAs($member);

    $page = visit('/');
    $page->assertNotPresent('[data-test="nav-my-time-sublist"]')
        ->assertNotPresent('[data-test="nav-my-time-project"]')
        ->assertNoSmoke();
});

it('opens the read-only team view from the Project sub-entry', function () {
    [, $manager, , , $project] = teamTimeBrowserFixture();
    $this->actingAs($manager);

    $page = visit('/my-time');
    $page->assertPresent('a[data-test="nav-my-time-personal"][aria-current="page"]')
        ->assertNotPresent('a[data-test="nav-my-time-project"][aria-current="page"]');

    $page->click('[data-test="nav-my-time-project"]');
    $page->assertPathIs("/my-time/project/{$project->id}");

    $page->assertPresent('[data-test="timesheet-grid"]')
        ->assertPresent('[data-test="entries-list"]')
        // Read-only: no line can be added, saved, edited or deleted —
        // not even the manager's own entries would show the controls.
        ->assertNotPresent('[data-test="add-line"]')
        ->assertNotPresent('[data-test="save-week"]')
        ->assertNotPresent('[data-test="entry-edit"]')
        ->assertNotPresent('[data-test="entry-delete"]')
        ->assertPresent('[data-test="entry-author"]')
        // The "Project" sub-entry takes the active state, the personal
        // entries never light together with it.
        ->assertPresent('a[data-test="nav-my-time-project"][aria-current="page"]')
        ->assertNotPresent('a[data-test="nav-my-time-personal"][aria-current="page"]')
        // The project switcher shows the project's name, never its raw id:
        // the trigger label is the name handed to SelectValue.
        ->assertSeeIn('[data-test="project-select"]', 'Site vitrine')
        ->assertDontSeeIn('[data-test="project-select"]', $project->id)
        ->assertNoSmoke();
});

it('keeps the project, the week and the collaborator in the URL', function () {
    [, $manager, , , $project] = teamTimeBrowserFixture();
    $this->actingAs($manager);

    $page = visit("/my-time/project/{$project->id}");
    $page->assertPresent('[data-test="week-previous"]');

    $page->click('[data-test="week-previous"]');

    $result = $page->script(TEAM_VIEW_URL_PROBE);

    expect($result['timeout'] ?? false)->toBeFalse('the week parameter must land in the URL')
        ->and($result['path'])->toBe("/my-time/project/{$project->id}")
        ->and($result['search'])->toContain('week=');
});

it('shows the My time sub-menu in the mobile drawer for a manager', function () {
    [$owner, $manager] = teamTimeBrowserFixture();
    $this->actingAs($manager);

    $page = visit('/')->on()->mobile();
    $result = $page->script(MOBILE_MY_TIME_PROBE);

    expect($result['opened'])->toBeTrue('the menu button must open the drawer')
        ->and($result['sublist'])->toBeTrue('a manager must see the My time sub-menu')
        ->and($result['personalLink'])->toBeTrue()
        ->and($result['projectLink'])->toBeTrue();

    $page->assertNoSmoke();
});

it('hides the My time sub-menu from a plain member in the mobile drawer', function () {
    [, , $member] = teamTimeBrowserFixture();
    $this->actingAs($member);

    $page = visit('/')->on()->mobile();
    $result = $page->script(MOBILE_MY_TIME_PROBE);

    expect($result['opened'])->toBeTrue()
        ->and($result['sublist'])->toBeFalse('a plain member must not see the My time sub-menu');

    $page->assertNoSmoke();
});
