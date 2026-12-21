<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\MoveIssue;
use App\Enums\WorkspaceRole;
use App\Models\Invitation;
use App\Models\Issue;
use App\Models\Status;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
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

/**
 * Moves the mouse over a recharts chart at fractions of its width and
 * height so the chart tooltip reads the point or category band under it —
 * chart values live in the SVG geometry otherwise, out of reach of the DOM
 * assertions.
 */
function hoverChartAt(PendingAwaitablePage $page, string $chartTestId, float $xFraction, float $yFraction): void
{
    $page->script(<<<JS
        (() => {
            const wrapper = document.querySelector('[data-test="{$chartTestId}"] .recharts-wrapper');

            if (! wrapper) {
                return false;
            }

            const rect = wrapper.getBoundingClientRect();
            wrapper.dispatchEvent(new MouseEvent('mousemove', {
                clientX: rect.left + rect.width * {$xFraction},
                clientY: rect.top + rect.height * {$yFraction},
                bubbles: true,
            }));

            return true;
        })()
        JS);
}

/**
 * JS predicate: the burn-up tooltip shows one named series reading one
 * value — the recharts default tooltip renders name and value in separate
 * spans of each item.
 */
function burnupTooltipReads(string $series, string $value): string
{
    return "Array.from(document.querySelectorAll('[data-test=\"burnup-chart\"] .recharts-tooltip-item')).some((item) => { const name = item.querySelector('.recharts-tooltip-item-name'); const reading = item.querySelector('.recharts-tooltip-item-value'); return name !== null && reading !== null && name.textContent === '{$series}' && reading.textContent === '{$value}'; })";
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

it('draws the burn-up as two cumulative curves above its summary', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // The burn-up view is a time series of the trends card: its rail icon
    // mounts the pane, which draws the two cumulative curves — opened
    // (scope) and done (realised) — and nothing else.
    $page->click('@trends-view-burnup');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="burnup-chart"] .recharts-line-curve\').length === 2',
        'the burn-up draws its two cumulative curves',
    );

    $page->assertAttribute('@trends-view-burnup', 'aria-pressed', 'true')
        ->assertVisible('@burnup-summary')
        ->assertVisible('@burnup-chart')
        ->assertMissing('[data-test="trends-type-chart"]')
        ->assertNoSmoke();
});

it('reads the burn-up summary from the seeded project', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');
    $page->click('@trends-view-burnup');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="burnup-chart"] .recharts-line-curve\').length === 2',
        'the burn-up draws its two cumulative curves',
    );

    // Seeded project: 5 open tickets (3 backlog + 2 in progress), 10
    // opened in the window, none closed in it — the 4 done tickets
    // predate the window and enter through the baseline.
    $page->assertSeeIn('@burnup-remaining', '5')
        ->assertSeeIn('@burnup-net', '10')
        ->assertSeeIn('@burnup-done-total', '4')
        ->assertNoSmoke();
});

it('counts the closures journalled inside the window in the burn-up baseline', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    // D4 left the done category and re-entered it inside the window: one
    // of the four done tickets carries a journalled closure dated yesterday,
    // the other three predate the window.
    $done = Issue::where('project_id', $project->id)->where('title', 'D4')->firstOrFail();
    $statuses = Status::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->keyBy(fn (Status $status) => $status->category->value);

    MoveIssue::run($done, $statuses['backlog']->id);
    MoveIssue::run($done, $statuses['done']->id);

    DB::table('audit_events')
        ->where('issue_id', $done->id)
        ->where('type', 'issue.status_changed')
        ->orderByDesc('created_at')
        ->limit(1)
        ->update(['created_at' => now()->subDay()->toDateTimeString()]);

    $page = visit('/projects/'.$project->id.'/health');
    $page->click('@trends-view-burnup');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="burnup-chart"] .recharts-line-curve\').length === 2',
        'the burn-up draws its two cumulative curves',
    );

    // The done curve ends at 4: the three closures that predate the window
    // plus the one journalled inside it — the summary reads that total.
    $page->assertSeeIn('@burnup-done-total', '4')
        ->assertSeeIn('@burnup-remaining', '5');

    // And it starts at the baseline, 3: early in the window, before the
    // journalled closure, the done curve reads 3 — not 0.
    hoverChartAt($page, 'burnup-chart', 0.25, 0.5);
    waitForProjectHealthPredicate(
        $page,
        burnupTooltipReads('Done cumulative', '3'),
        'the done curve reads its baseline of 3 early in the window',
    );

    // The far end of the window reads the total, 4.
    hoverChartAt($page, 'burnup-chart', 0.99, 0.5);
    waitForProjectHealthPredicate(
        $page,
        burnupTooltipReads('Done cumulative', '4'),
        'the done curve ends at the total of 4',
    );

    $page->assertNoSmoke();
});

it('never lets the burn-up baseline go negative', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $this->actingAs($owner);

    $statuses = Status::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->keyBy(fn (Status $status) => $status->category->value);

    // One ticket closed twice inside the window (yesterday) and reopened
    // for good: two journalled closures, no done ticket left to carry
    // them — done minus closures would go negative without the floor.
    $ticket = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Reopened twice',
        'status_id' => $statuses['backlog']->id,
    ]);

    foreach ([1, 2] as $closure) {
        MoveIssue::run($ticket, $statuses['done']->id);

        DB::table('audit_events')
            ->where('issue_id', $ticket->id)
            ->where('type', 'issue.status_changed')
            ->orderByDesc('created_at')
            ->limit(1)
            ->update(['created_at' => now()->subDay()->toDateTimeString()]);

        MoveIssue::run($ticket, $statuses['backlog']->id);
    }

    $page = visit('/projects/'.$project->id.'/health');
    $page->click('@trends-view-burnup');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="burnup-chart"] .recharts-line-curve\').length === 2',
        'the burn-up draws its two cumulative curves',
    );

    // The total reads the two closures: the baseline floored at zero adds
    // nothing — unclamped it would subtract them and read 0.
    $page->assertSeeIn('@burnup-done-total', '2');

    // The curve starts at zero, not below it.
    hoverChartAt($page, 'burnup-chart', 0.25, 0.5);
    waitForProjectHealthPredicate(
        $page,
        burnupTooltipReads('Done cumulative', '0'),
        'the done curve starts at zero',
    );

    // No axis tick goes below zero.
    $page->assertScript(
        'Array.from(document.querySelectorAll(\'[data-test="burnup-chart"] .recharts-cartesian-axis-tick-value\')).every((tick) => !/[-−]/.test(tick.textContent))',
    );

    $page->assertNoSmoke();
});

it('keeps the burn-up view on a period switch and reloads it partially', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    // One ticket older than the 30-day window but inside the 90-day one:
    // the period switch moves it into the opened sum.
    $old = Issue::where('project_id', $project->id)->where('title', 'B3')->firstOrFail();
    DB::table('issues')
        ->where('id', $old->id)
        ->update(['created_at' => now()->subDays(60)->toDateTimeString()]);

    $page = visit('/projects/'.$project->id.'/health');
    $page->click('@trends-view-burnup');
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="burnup-chart"] .recharts-line-curve\').length === 2',
        'the burn-up draws its two cumulative curves',
    );

    // Outside the 30-day window: the period net counts 9 openings.
    $page->assertSeeIn('@burnup-net', '9');

    $page->click('@trends-period')
        ->click('[role="option"]:has-text("Last 90 days")');

    // The partial reload lands: the series change reaches the view while
    // the view itself survives — a full reload would fall back to the
    // default view.
    waitForProjectHealthPredicate(
        $page,
        'document.querySelector(\'[data-test="burnup-net"]\').textContent.includes("10")',
        'the period net counts the ticket opened 60 days ago',
    );

    $page->assertAttribute('@trends-view-burnup', 'aria-pressed', 'true')
        ->assertSeeIn('@trends-period', 'Last 90 days')
        ->assertNoSmoke();
});

it('lists the workload chart rows by estimated hours, hour-less members last', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $owner->update(['name' => 'Alice']);

    // Alice carries 10 estimated / 8 logged hours, Bob 4 estimated, Carol
    // none — the roster the chart reads.
    seedWorkloadHours($workspace, $project, $owner, 'Alice task', 10.0, 8.0);
    $bob = addProjectRosterMember($workspace, $project, 'Bob');
    seedWorkloadHours($workspace, $project, $bob, 'Bob task', 4.0, 0.0);
    addProjectRosterMember($workspace, $project, 'Carol');

    $this->actingAs($owner);
    $page = visit('/projects/'.$project->id.'/health');

    // Alice (10 + 8) and Bob (4) carry the bars; Carol, without hours,
    // draws none.
    waitForProjectHealthPredicate(
        $page,
        'Array.from(document.querySelectorAll(\'[data-test="workload-chart"] .recharts-bar-rectangle\')).filter((bar) => bar.getBBox().width > 0).length === 3',
        'the workload chart draws the bars of the members with hours',
    );

    // One row per member, estimated hours descending: Alice leads, then
    // Bob, Carol last. The axis labels render outside the axis wrapper
    // (recharts splits its SVG surfaces), so the predicate reads every
    // non-numeric tick and asserts the visual top-to-bottom order.
    waitForProjectHealthPredicate(
        $page,
        '(() => { const ticks = Array.from(document.querySelectorAll(\'[data-test="workload-chart"] .recharts-cartesian-axis-tick-value\')).filter((tick) => !/^\\d+$/.test(tick.textContent)).map((tick) => ({ text: tick.textContent, top: tick.getBoundingClientRect().top })); const alice = ticks.find((tick) => tick.text === \'Alice\'); const bob = ticks.find((tick) => tick.text === \'Bob\'); const carol = ticks.find((tick) => tick.text === \'Carol\'); return alice !== undefined && bob !== undefined && carol !== undefined && alice.top < bob.top && bob.top < carol.top; })()',
        'the workload chart lists the members by estimated hours',
    );

    // The hour labels ride the bar ends; Carol, without hours, carries
    // none — the chart's only labels are the three hours it plots, so no
    // zero label can sneak in (a plain "no 0 h" check would match inside
    // "10 h").
    waitForProjectHealthPredicate(
        $page,
        '(() => { const labels = Array.from(document.querySelectorAll(\'[data-test="workload-chart"] .recharts-label-list text\')).map((node) => node.textContent.trim()); return labels.length === 3 && labels.includes(\'10 h\') && labels.includes(\'8 h\') && labels.includes(\'4 h\'); })()',
        'the hour-less members carry no zero label',
    );

    $page->assertSeeIn('@workload-chart', '10 h')
        ->assertSeeIn('@workload-chart', '8 h')
        ->assertSeeIn('@workload-chart', '4 h')
        ->assertNoSmoke();
});

it('draws one estimated and one logged bar per member with hours', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $owner->update(['name' => 'Alice']);

    seedWorkloadHours($workspace, $project, $owner, 'Alice task', 10.0, 8.0);
    addProjectRosterMember($workspace, $project, 'Carol');

    $this->actingAs($owner);
    $page = visit('/projects/'.$project->id.'/health');

    // Alice is the only member with hours: her estimate and logged bars
    // are the chart's two visible bars — Carol, without hours, draws none.
    waitForProjectHealthPredicate(
        $page,
        'Array.from(document.querySelectorAll(\'[data-test="workload-chart"] .recharts-bar-rectangle\')).filter((bar) => bar.getBBox().width > 0).length === 2',
        'the chart draws Alice\'s two bars',
    );

    $page->assertSeeIn('@workload-chart', '10 h')
        ->assertSeeIn('@workload-chart', '8 h')
        ->assertNoSmoke();
});

it('shows the estimate, the logged hours and the consumption in the workload tooltip', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    $owner->update(['name' => 'Alice']);

    seedWorkloadHours($workspace, $project, $owner, 'Alice task', 10.0, 8.0);
    addProjectRosterMember($workspace, $project, 'Carol');

    $this->actingAs($owner);
    $page = visit('/projects/'.$project->id.'/health');

    // The chart mounts first — a mousemove dispatched before the mount is
    // lost — then Alice's row (the first band): the tooltip reads her
    // estimate, her logged hours and the consumption they make, 80%.
    waitForProjectHealthPredicate(
        $page,
        'document.querySelectorAll(\'[data-test="workload-chart"] .recharts-bar-rectangle\').length > 0',
        'the workload chart is mounted',
    );

    hoverChartAt($page, 'workload-chart', 0.5, 0.15);

    waitForProjectHealthPredicate(
        $page,
        '(() => { const tooltip = document.querySelector(\'[data-test="workload-chart"] .recharts-tooltip-wrapper\'); return tooltip !== null && tooltip.textContent.includes("10 h") && tooltip.textContent.includes("8 h") && tooltip.textContent.includes("80%"); })()',
        'the tooltip shows the estimate, the logged hours and the consumption',
    );

    $page->assertNoSmoke();
});

it('hides the workload chart from a member without the global KPIs', function () {
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);

    // Mona is a roster member with workload hours of her own — but she
    // does not manage the project: the team workload card, chart included,
    // stays out of her health page.
    $mona = addProjectRosterMember($workspace, $project, 'Mona');
    seedWorkloadHours($workspace, $project, $mona, 'Mona task', 6.0, 2.0);

    $this->actingAs($mona);
    $page = visit('/projects/'.$project->id.'/health');

    $page->assertMissing('@team-workload')
        ->assertMissing('@workload-chart')
        ->assertNoSmoke();
});

it('shows a localized empty state in the workload chart when no member has hours', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $project = seedProjectWithHealth($workspace, $owner);
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // The roster exists — the owner — but no issue carries an assignee:
    // nobody has estimated or logged hours, the chart has nothing to bar.
    $page->assertVisible('@team-workload')
        ->assertVisible('@workload-chart')
        ->assertSeeIn('@chart-empty', 'No estimated or logged hours yet')
        ->assertNoSmoke();
});
