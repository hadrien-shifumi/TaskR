<?php

use App\Enums\WorkspaceRole;
use App\Models\Invitation;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Support\Str;

it('shows the project health overview badge and the health page indicators', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects');

    // Scenario "Badge de statut sur la liste" (project-health).
    $page->assertSee('Late');

    // The project name is the row's link to its health page.
    $page->click('tr:has-text("Refonte site vitrine") a:has-text("Refonte site vitrine")');

    // Scenario "Consultation de la page Health": the pagebar carries the
    // project name, its computed health badge and the target date meta.
    $page->assertSee('Issues distribution')
        ->assertSee('Late issues in this project');

    // Pagebar meta: the target date is passed.
    $page->assertSeeIn('@pagebar-meta', 'target:')
        ->assertSeeIn('@pagebar-meta', 'overdue');

    // Scenario "Répartition par catégorie": 3 backlog, 2 in progress, 4 done, 1 cancelled.
    $page->assertSeeIn('@dist-backlog', '3');
    $page->assertSeeIn('@dist-in_progress', '2');
    $page->assertSeeIn('@dist-done', '4');
    $page->assertSeeIn('@dist-cancelled', '1');

    // Completion: 4 done of 10 issues = 40% — cancelled issues count in the
    // total but not as done (maquette: "12 done + 1 cancelled sur 17" → 71 %).
    $page->assertSeeIn('@stat-completed', '40 %')
        ->assertSee('4 done + 1 cancelled of 10 issues');

    // Scenario "Issue due dépassée".
    $page->assertSeeIn('@stat-overdue', '1');

    // Scenario "Consommation à 80 % sur le travail ouvert" (D1's 100h/100h,
    // done, must stay excluded from the ratio).
    $page->assertSeeIn('@stat-hours', '8 / 10 h')
        ->assertSee('logged / estimated · 80% consumed');

    // Scenario "Projet en retard": target date passed, 40% done, expected 100%.
    $page->assertSeeIn('@projection-status', 'Late');

    // The late issues table exposes the overdue issue.
    $page->assertSee('IP1');

    // Aside projection: done vs expected at this date, with the weighted and
    // leaf completion variants under the done bar.
    $page->assertSeeIn('@projection-done', '40%')
        ->assertSeeIn('@projection-expected', '100%')
        ->assertPresent('@stat-weighted')
        ->assertPresent('@stat-leaf');
    $page->assertMissing('@stat-projection');

    app(WorkspaceContext::class)->set($workspace);
    expect($project->name)->toBe('Refonte site vitrine');

    $page->assertNoSmoke();
});

it('lists a member who joined through a scoped invitation in the team workload', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);

    // Invitation of a member announced on this project only.
    $newcomer = User::factory()->create([
        'name' => 'Newcomer',
        'email' => 'newcomer@example.com',
    ]);
    $invitation = Invitation::withoutWorkspaceScope()->create([
        'workspace_id' => $workspace->id,
        'email' => 'newcomer@example.com',
        'role' => WorkspaceRole::Member->value,
        'token' => Str::random(64),
        'expires_at' => now()->addDays(7),
    ]);
    $invitation->attachScope([$project->id]);

    // The newcomer accepts through the invitation landing page and logs in.
    $page = visit("/invitations/{$invitation->token}/accept");

    $page->assertSee('Accept the invitation')
        ->click('Accept the invitation');

    $page->assertPathIs('/login')
        ->fill('email', 'newcomer@example.com')
        ->fill('password', 'password')
        ->click('button[type="submit"]');

    $page->assertPathIs('/')
        ->assertSee('WS')
        ->assertNoSmoke();

    app(WorkspaceContext::class)->set($workspace);

    // The announced perimeter also joined the newcomer to the project team.
    expect($project->projectMembers()->where('user_id', $newcomer->id)->exists())->toBeTrue();

    // The owner sees the newcomer in the team workload of the health page.
    $this->actingAs($owner);

    $page = visit("/projects/{$project->id}/health");

    $page->assertVisible('@team-workload')
        ->assertSeeIn('@team-workload', 'Newcomer')
        ->assertNoSmoke();
});

it('recalculates the projection when the target date is edited', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // The project starts late: target date passed, 100% expected at this date.
    $page->assertSeeIn('@projection-expected', '100%');

    // Scenario "Édition de la date cible": moving the target date forward
    // recalculates the projection immediately (projects.update).
    $newTarget = now()->addDays(60)->toDateString();
    $page->fill('@target-date-input', $newTarget)
        ->click('@recalculate-projection')
        ->wait(1);

    // The recalculated projection renders on the health page itself: nothing
    // has elapsed yet, so 0% is expected and the project is back on track.
    $page->assertPathIs('/projects/'.$project->id.'/health')
        ->assertSeeIn('@projection-done', '40%')
        ->assertSeeIn('@projection-expected', '0%')
        ->assertSeeIn('@projection-status', 'On track')
        ->assertSeeIn('@pagebar-meta', 'target:')
        ->assertDontSeeIn('@pagebar-meta', 'overdue');

    app(WorkspaceContext::class)->set($workspace);
    expect($project->fresh()->target_date->toDateString())->toBe($newTarget);

    $page->assertNoSmoke();
});

it('shows the daily trend chart with its period selector', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // Scenario "Graphiques d'évolution": the trends card renders with its
    // three series legend (opened / closed / moved) and the period selector.
    $page->assertVisible('@trends')
        ->assertSee('Issue trends')
        ->assertSee('Opened')
        ->assertSee('Moved')
        ->assertSeeIn('@trends-period', 'Last 30 days');

    // The ten seeded issues were all created today: the opened series
    // carries them on the last day of the window.
    $page->assertVisible('@trends-chart');

    // The chart actually draws: the SVG surface inside the pane (role
    // "application", the legend icons carry their own surfaces) and one
    // curve per series (opened / closed / moved) — recharts renders nothing
    // when the container size is never reported.
    $page->assertVisible('[data-test="trends-chart"] svg.recharts-surface[role="application"]')
        ->assertCount('[data-test="trends-chart"] .recharts-line-curve', 3);

    // Switching the period recomputes the series server-side and updates
    // the selector label in place.
    $page->click('@trends-period')
        ->click('[role="option"]:has-text("Last 90 days")')
        ->wait(1)
        ->assertSeeIn('@trends-period', 'Last 90 days');

    $page->assertNoSmoke();
});

it('splits the trends card with an issues-by-type pie chart excluding cancelled', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // The trends card splits vertically: the line chart keeps its pane, the
    // pie chart renders beside it with the visible categories only.
    $page->assertVisible('@trends')
        ->assertVisible('@trends-chart')
        ->assertVisible('@trends-type-chart');

    // The pie actually draws its three visible slices (backlog / in progress /
    // done — cancelled excluded): recharts 3 renders no SVG at all when the
    // chart never reports a container size.
    $page->assertCount('[data-test="trends-type-chart"] .recharts-pie-sector', 3);

    // Seeded distribution: 3 backlog, 2 in progress, 4 done — the pie legend
    // carries the same counts.
    $page->assertSeeIn('@pie-legend-backlog', '3')
        ->assertSeeIn('@pie-legend-in_progress', '2')
        ->assertSeeIn('@pie-legend-done', '4');

    // The legend sits on a single horizontal row, mirroring the line chart's
    // legend: every item shares the same vertical position.
    $page->assertScript(
        'Array.from(document.querySelectorAll(\'[data-test="trends-type-legend"] li\')).every((item) => item.offsetTop === document.querySelector(\'[data-test="trends-type-legend"] li\').offsetTop)',
    );

    // Cancelled tickets never appear in the pie (archived ones are already
    // absent from the payload).
    $page->assertDontSeeIn('@trends-type', 'Cancelled');

    // The period selector still reloads the trends only: the pie is a
    // current snapshot and survives the switch — sectors and all.
    $page->click('@trends-period')
        ->click('[role="option"]:has-text("Last 90 days")')
        ->wait(1)
        ->assertSeeIn('@trends-period', 'Last 90 days')
        ->assertVisible('@trends-type-chart')
        ->assertCount('[data-test="trends-type-chart"] .recharts-pie-sector', 3);

    $page->assertNoSmoke();
});
