<?php

use App\Enums\WorkspaceRole;
use App\Models\Invitation;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Support\Str;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * Waits (bounded) for a client-side JS predicate: recharts only draws a
 * chart once its container has reported a size, a frame after the click
 * that mounts the pane, and Inertia updates a prop after its round trip.
 */
function waitForProjectHealthPredicate(PendingAwaitablePage $page, string $expectation, string $subject): void
{
    $deadline = 5000;

    $result = $page->script(<<<JS
        (async () => {
            const deadline = Date.now() + {$deadline};

            while (Date.now() < deadline) {
                if ({$expectation}) {
                    return true;
                }

                await new Promise((resolve) => setTimeout(resolve, 50));
            }

            return false;
        })()
        JS);

    if ($result !== true) {
        throw new RuntimeException("Project health condition not met: {$subject}");
    }
}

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

it('switches the trends card between the trend chart and the issues-by-type pie with an icon rail', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // Scenario "Graphiques d'évolution": one chart at a time. The card
    // opens on the trend view — the rail's line icon is pressed and the pie
    // pane is not rendered at all.
    $page->assertVisible('@trends')
        ->assertVisible('@trends-chart')
        ->assertMissing('@trends-type-chart')
        ->assertAttribute('@trends-view-trends', 'aria-pressed', 'true')
        ->assertAttribute('@trends-view-type', 'aria-pressed', 'false');

    // The switcher is a vertical icon rail on the left of the chart: its
    // two icons stack (same horizontal position) and sit left of the chart.
    $page->assertScript(
        '(() => { const [first, second] = document.querySelectorAll(\'[data-test="trends-views"] button\'); return first.offsetLeft === second.offsetLeft && second.offsetTop > first.offsetTop; })()',
    );
    $page->assertScript(
        'document.querySelector(\'[data-test="trends-views"]\').getBoundingClientRect().right < document.querySelector(\'[data-test="trends-chart"]\').getBoundingClientRect().left',
    );

    // The pie icon swaps the pane for the issues-by-type view: the line
    // chart is gone, the pressed state moves, and the pie draws its three
    // visible slices (backlog / in progress / done — cancelled excluded).
    $page->click('@trends-view-type');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="trends-type-chart"] .recharts-pie-sector\').length === 3',
        'the pie draws its three sectors',
    );

    $page->assertAttribute('@trends-view-type', 'aria-pressed', 'true')
        ->assertAttribute('@trends-view-trends', 'aria-pressed', 'false')
        ->assertSee('Issues by type')
        ->assertVisible('@trends-type-chart')
        ->assertMissing('@trends-chart')
        ->assertCount('[data-test="trends-type-chart"] .recharts-pie-sector', 3);

    // Seeded distribution: 3 backlog, 2 in progress, 4 done — the pie legend
    // carries the same counts, on a single horizontal row mirroring the line
    // chart's legend.
    $page->assertSeeIn('@pie-legend-backlog', '3')
        ->assertSeeIn('@pie-legend-in_progress', '2')
        ->assertSeeIn('@pie-legend-done', '4')
        ->assertScript(
            'Array.from(document.querySelectorAll(\'[data-test="trends-type-legend"] li\')).every((item) => item.offsetTop === document.querySelector(\'[data-test="trends-type-legend"] li\').offsetTop)',
        )
        ->assertDontSeeIn('@trends-type', 'Cancelled');

    // The line icon swaps back: the trend chart draws its three curves
    // again and the pie pane is gone.
    $page->click('@trends-view-trends');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="trends-chart"] .recharts-line-curve\').length === 3',
        'the trend chart draws its three curves',
    );

    $page->assertVisible('@trends-chart')
        ->assertMissing('@trends-type-chart')
        ->assertCount('[data-test="trends-chart"] .recharts-line-curve', 3)
        ->assertAttribute('@trends-view-trends', 'aria-pressed', 'true');

    // The period selector still reloads the trends only: the pie is a
    // current snapshot and survives the switch — sectors and all.
    $page->click('@trends-period')
        ->click('[role="option"]:has-text("Last 90 days")');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelector(\'[data-test="trends-period"]\').textContent.includes("Last 90 days")',
        'the period selector shows the new period',
    );

    $page->click('@trends-view-type');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="trends-type-chart"] .recharts-pie-sector\').length === 3',
        'the pie still draws its three sectors after the period switch',
    );

    $page->assertNoSmoke();
});

it('keeps every trends card test hook after the chart views split', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // T1 — socle des graphiques: splitting the card into a shell and one
    // component per view moves no hook. Card, rail, view buttons and the
    // trend view first.
    $page->assertVisible('@trends')
        ->assertVisible('@trends-views')
        ->assertVisible('@trends-view-trends')
        ->assertVisible('@trends-view-type')
        ->assertVisible('@trends-chart')
        ->assertVisible('@trends-period');

    // The issues-by-type view keeps its pane, chart and legend hooks.
    $page->click('@trends-view-type');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="trends-type-chart"] .recharts-pie-sector\').length === 3',
        'the pie draws its three sectors',
    );

    $page->assertVisible('@trends-type')
        ->assertVisible('@trends-type-chart')
        ->assertVisible('@trends-type-legend')
        ->assertVisible('@pie-legend-backlog')
        ->assertVisible('@pie-legend-in_progress')
        ->assertVisible('@pie-legend-done')
        ->assertNoSmoke();
});

it('renders one rail button per registered chart view and mounts only the pressed pane', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $views = array_keys(registeredChartViews());
    $page = visit('/projects/'.$project->id.'/health');

    $page->assertVisible('@trends-views')
        ->assertCount('[data-test="trends-views"] button', count($views));

    foreach ($views as $key) {
        // Hovering the icon opens its tooltip, with the view title — the
        // same text as the accessible name, never a raw i18n key.
        $page->assertAttributeDoesntContain("@trends-view-{$key}", 'aria-label', 'projectHealth.');
        $page->hover("@trends-view-{$key}");
        waitForProjectHealthPredicate(
            $page,
            'Array.from(document.querySelectorAll(\'[data-slot="tooltip-content"]\')).some((node) => node.textContent.trim() === document.querySelector(\'[data-test="trends-view-'.$key.'"]\').getAttribute(\'aria-label\'))',
            "the {$key} rail icon shows its tooltip",
        );

        // Pressing the icon mounts its pane and moves the pressed state: the
        // other icons release.
        $page->click("@trends-view-{$key}");
        $page->assertAttribute("@trends-view-{$key}", 'aria-pressed', 'true');

        foreach ($views as $other) {
            if ($other !== $key) {
                $page->assertAttribute("@trends-view-{$other}", 'aria-pressed', 'false');
            }
        }

        // The pane heading carries the view title.
        waitForProjectHealthPredicate(
            $page,
            'document.querySelector(\'[data-test="trends-pane"] h2\') !== null && document.querySelector(\'[data-test="trends-pane"] h2\').textContent.trim() === document.querySelector(\'[data-test="trends-view-'.$key.'"]\').getAttribute(\'aria-label\')',
            "the {$key} pane heading names the view",
        );

        // One chart at a time: the pressed view draws its graph and no
        // other view is mounted in the card.
        waitForProjectHealthPredicate(
            $page,
            'document.querySelectorAll(\'[data-test="trends"] svg.recharts-surface[role="application"]\').length === 1',
            "the {$key} view draws one chart and no other view is mounted",
        );
    }

    $page->assertNoSmoke();
});

it('renders the period selector only on the time series views', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // Time series views share the period selector in their pane header —
    // it reloads the series prop only. Snapshots ignore the period: their
    // header carries the title alone.
    foreach (registeredChartViews() as $key => $timeSeries) {
        $page->click("@trends-view-{$key}");
        waitForProjectHealthPredicate(
            $page,
            'document.querySelector(\'[data-test="trends-pane"] h2\') !== null && document.querySelector(\'[data-test="trends-pane"] h2\').textContent.trim() === document.querySelector(\'[data-test="trends-view-'.$key.'"]\').getAttribute(\'aria-label\')',
            "the {$key} pane is on display",
        );

        $page->assertScript(
            'document.querySelector(\'[data-test="trends-pane-header"] [data-test="trends-period"]\') !== null',
            $timeSeries,
        );
    }

    $page->assertNoSmoke();
});

it('wraps the chart rail into a new column instead of hiding icons', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    $page->assertVisible('@trends-chart')
        ->assertNoSmoke();

    // The rail never grows taller than the chart zone (h-64): an icon that
    // does not fit stacks in a second column instead of overflowing or
    // being clipped. The registry holds two views today — clone the
    // pressed icon until the rail outgrows the chart zone.
    $laidOut = $page->script(<<<'JS'
        (() => {
            const rail = document.querySelector('[data-test="trends-views"]');
            const zone = document.querySelector('[data-test="trends-chart"]').getBoundingClientRect();
            const prototype = rail.querySelector('button');

            for (let index = 0; index < 12; index += 1) {
                rail.appendChild(prototype.cloneNode(true));
            }

            const buttons = Array.from(rail.querySelectorAll('button'));
            const railBox = rail.getBoundingClientRect();
            const columns = new Set(buttons.map((button) => button.offsetLeft));
            const inside = (box) => box.top >= railBox.top && box.bottom <= railBox.bottom + 1 && box.left >= railBox.left && box.right <= railBox.right + 1;

            // Icons keep stacking top to bottom: each column holds several of them.
            const stacked = Array.from(columns).every((left) => buttons.filter((button) => button.offsetLeft === left).length > 1);

            return railBox.height <= zone.height
                && columns.size >= 2
                && stacked
                && buttons.every((button) => inside(button.getBoundingClientRect()));
        })()
        JS);

    expect($laidOut)->toBeTrue();
});

it('shows a localized empty state with an icon when a chart has nothing to plot', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $this->actingAs($owner);

    // An empty project: the issues-by-type view has no slice to draw.
    $page = visit('/projects/'.$project->id.'/health');
    $page->click('@trends-view-type');

    // English: an icon and one sentence, centered inside the chart zone
    // height (h-64) — never an empty chart nor a misleading zero.
    $page->assertVisible('@chart-empty')
        ->assertSeeIn('@chart-empty', 'No issues')
        ->assertPresent('[data-test="chart-empty"] svg')
        ->assertMissing('[data-test="trends-type-chart"] .recharts-surface');

    $centered = $page->script(<<<'JS'
        (() => {
            const zone = document.querySelector('[data-test="trends-type-chart"]').getBoundingClientRect();
            const empty = document.querySelector('[data-test="chart-empty"]').getBoundingClientRect();
            const center = (box) => ({ x: (box.left + box.right) / 2, y: (box.top + box.bottom) / 2 });
            const zoneCenter = center(zone);
            const emptyCenter = center(empty);

            return zone.height === 256
                && empty.top >= zone.top
                && empty.bottom <= zone.bottom
                && Math.abs(emptyCenter.x - zoneCenter.x) <= 1
                && Math.abs(emptyCenter.y - zoneCenter.y) <= 1;
        })()
        JS);

    expect($centered)->toBeTrue();

    $page->assertNoSmoke();

    // French: the same view reads in the user's locale — the rail name and
    // the empty sentence alike.
    $owner->update(['locale' => 'fr']);
    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');
    $page->click('@trends-view-type');

    $page->assertAttribute('@trends-view-type', 'aria-label', 'Tickets par type')
        ->assertAttribute('@trends-view-trends', 'aria-label', 'Évolution des tickets')
        ->assertSeeIn('@chart-empty', 'Aucun ticket')
        ->assertNoSmoke();
});
