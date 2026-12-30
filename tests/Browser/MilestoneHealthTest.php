<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Milestones\CloseMilestone;
use App\Actions\Milestones\CreateMilestone;
use App\Actions\Milestones\SetIssueMilestone;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Browser fixture of the milestone-health scenarios: an owner with a
 * project, statuses keyed by category, ready to seed milestones with
 * dates, closure and attached issues.
 *
 * @return array{owner: User, workspace: Workspace, project: Project, statuses: Collection<string, Status>}
 */
function seedMilestoneHealthScenario(): array
{
    [$owner, $workspace, $project] = setupBrowserWorkspace(withProject: true);
    app(WorkspaceContext::class)->set($workspace);

    $statuses = Status::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->keyBy(fn (Status $status) => $status->category->value);

    return [
        'owner' => $owner,
        'workspace' => $workspace,
        'project' => $project,
        'statuses' => $statuses,
    ];
}

/**
 * Creates an issue in the project and attaches it to the milestone.
 *
 * @param  Collection<string, Status>  $statuses
 */
function attachIssueToHealthMilestone(Workspace $workspace, Project $project, Milestone $milestone, Collection $statuses, string $category, string $title, User $owner): Issue
{
    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => $title,
        'status_id' => $statuses[$category]->id,
    ]);
    SetIssueMilestone::run($issue, $milestone->id, $owner);

    return $issue;
}

it('renders the per-milestone trajectory with badges, real percentages and the late panel absent', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'project' => $project, 'statuses' => $statuses] = seedMilestoneHealthScenario();

    // Version 1: started a month ago, target a month ahead, 1 done + 1 open issue.
    $version = CreateMilestone::run($project, [
        'title' => 'Version 1',
        'start_date' => now()->subMonth()->toDateString(),
        'target_date' => now()->addMonth()->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $version, $statuses, 'done', 'Done issue', $owner);
    attachIssueToHealthMilestone($workspace, $project, $version, $statuses, 'backlog', 'Open issue', $owner);

    // Sprint 1: no dates, no issues — no badge, expected "—".
    $sprint = CreateMilestone::run($project, ['title' => 'Sprint 1'], $owner);

    // Closed on time: target today, closed now → achieved.
    $closedOnTime = CreateMilestone::run($project, [
        'title' => 'Closed on time',
        'target_date' => now()->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $closedOnTime, $statuses, 'done', 'Done 2', $owner);
    CloseMilestone::run($closedOnTime, $owner);

    // Closed late: target yesterday, closed now → missed, never in the late panel.
    $closedLate = CreateMilestone::run($project, [
        'title' => 'Closed late',
        'target_date' => now()->subDay()->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $closedLate, $statuses, 'done', 'Done 3', $owner);
    CloseMilestone::run($closedLate, $owner);

    // All done: target yesterday, not closed, every ticket done → achieved.
    $allDone = CreateMilestone::run($project, [
        'title' => 'All done',
        'target_date' => now()->subDay()->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $allDone, $statuses, 'done', 'Done 4', $owner);

    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    $page->assertPresent('[data-test="milestone-health-section"]');

    // Version 1: badge Upcoming, real 50%, expected present (not "—").
    $versionRow = "[data-test='milestone-health-row'][data-milestone-id='{$version->id}']";
    $page->assertPresent($versionRow);
    $page->assertSeeIn($versionRow.' [data-test="milestone-health-badge"]', 'Upcoming');
    $page->assertSeeIn($versionRow, '50%');
    $page->assertPresent($versionRow.' [title="Expected pace from the start to the target"]');

    // Sprint 1: no badge, expected "—".
    $sprintRow = "[data-test='milestone-health-row'][data-milestone-id='{$sprint->id}']";
    $page->assertPresent($sprintRow);
    $page->assertNotPresent($sprintRow.' [data-test="milestone-health-badge"]');
    $page->assertNotPresent($sprintRow.' [title="Expected pace from the start to the target"]');
    $page->assertNotPresent($sprintRow.' [title="Done issues / unarchived issues"]');

    // Closed on time → Achieved.
    $page->assertSeeIn("[data-test='milestone-health-row'][data-milestone-id='{$closedOnTime->id}'] [data-test='milestone-health-badge']", 'Achieved');

    // Closed late → Missed.
    $page->assertSeeIn("[data-test='milestone-health-row'][data-milestone-id='{$closedLate->id}'] [data-test='milestone-health-badge']", 'Missed');

    // All done → Achieved.
    $page->assertSeeIn("[data-test='milestone-health-row'][data-milestone-id='{$allDone->id}'] [data-test='milestone-health-badge']", 'Achieved');

    // No missed-and-open milestone → no late panel (the closed-late one is excluded too).
    $page->assertNotPresent('[data-test="late-milestones"]');

    $page->assertNoSmoke();
});

it('draws one gantt bar per dated milestone with the today marker', function () {
    ['owner' => $owner, 'project' => $project] = seedMilestoneHealthScenario();

    // Three dated milestones — the last one without a start date.
    CreateMilestone::run($project, [
        'title' => 'Dated alpha',
        'start_date' => now()->subDays(20)->toDateString(),
        'target_date' => now()->addDays(10)->toDateString(),
    ], $owner);
    CreateMilestone::run($project, [
        'title' => 'Dated beta',
        'start_date' => now()->subDays(10)->toDateString(),
        'target_date' => now()->addDays(20)->toDateString(),
    ], $owner);
    CreateMilestone::run($project, [
        'title' => 'Dated gamma',
        'target_date' => now()->addDays(30)->toDateString(),
    ], $owner);

    // Undated: stays in the table, never in the Gantt.
    CreateMilestone::run($project, ['title' => 'Undated milestone'], $owner);

    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    $page->assertVisible('[data-test="milestone-gantt"]');

    // One bar per dated milestone — the undated one carries none.
    $page->assertCount('[data-test="milestone-gantt"] [data-test="milestone-gantt-bar"]', 3);

    // The "today" marker stands over the tracks.
    $page->assertPresent('[data-test="milestone-gantt-today"]');

    // The undated milestone is still a row of the table.
    $page->assertSee('Undated milestone');

    $page->assertNoSmoke();
});

it('fills the gantt bar proportionally to the real percentage', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'project' => $project, 'statuses' => $statuses] = seedMilestoneHealthScenario();

    // Half done: 1 done + 1 backlog → real 50 %.
    $half = CreateMilestone::run($project, [
        'title' => 'Half done',
        'start_date' => now()->subDays(10)->toDateString(),
        'target_date' => now()->addDays(20)->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $half, $statuses, 'done', 'Done half', $owner);
    attachIssueToHealthMilestone($workspace, $project, $half, $statuses, 'backlog', 'Open half', $owner);

    // Fully done: 1 done → real 100 %.
    $full = CreateMilestone::run($project, [
        'title' => 'Fully done',
        'start_date' => now()->subDays(10)->toDateString(),
        'target_date' => now()->addDays(20)->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $full, $statuses, 'done', 'Done full', $owner);

    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // Measured widths: the filled portion of each bar is its real percentage.
    $ratios = $page->script(<<<JS
        (() => {
            const ratio = (id) => {
                const bar = document.querySelector("[data-test='milestone-gantt-bar'][data-milestone-id='" + id + "']");
                const fill = bar.querySelector('[data-test="milestone-gantt-fill"]');
                return fill.getBoundingClientRect().width / bar.getBoundingClientRect().width;
            };
            return { half: ratio('{$half->id}'), full: ratio('{$full->id}') };
        })()
    JS);

    expect($ratios['half'])->toBeGreaterThan(0.48);
    expect($ratios['half'])->toBeLessThan(0.52);
    expect($ratios['full'])->toBeGreaterThan(0.98);
    expect($ratios['full'])->toBeLessThan(1.02);

    $page->assertNoSmoke();
});

it('starts a milestone without start date at the project creation date', function () {
    ['owner' => $owner, 'project' => $project] = seedMilestoneHealthScenario();

    // The project was created 30 days ago.
    $createdAt = now()->subDays(30)->toDateString();
    DB::table('projects')->where('id', $project->id)->update(['created_at' => $createdAt.' 09:00:00']);

    // "Early start" begins 10 days before the project creation: it anchors
    // the Gantt domain's left edge.
    $early = CreateMilestone::run($project, [
        'title' => 'Early start',
        'start_date' => now()->subDays(40)->toDateString(),
        'target_date' => now()->addDays(10)->toDateString(),
    ], $owner);

    // "No start date" carries none: its effective start is the project creation.
    $noStart = CreateMilestone::run($project, [
        'title' => 'No start date',
        'target_date' => now()->addDays(20)->toDateString(),
    ], $owner);

    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    // Domain: [day -40, day +20] — 60 days wide. The no-start bar begins at
    // the project creation (day -30): 10/60 = 1/6 of the track, while the
    // early-start bar sits at the left edge. A bar anchored at the domain
    // start (0) or at its own target (100 %) would miss this.
    $fractions = $page->script(<<<JS
        (() => {
            const track = document.querySelector('[data-test="milestone-gantt-tracks"]').getBoundingClientRect();
            const bar = (id) => document.querySelector("[data-test='milestone-gantt-bar'][data-milestone-id='" + id + "']").getBoundingClientRect();
            const noStart = bar('{$noStart->id}');
            const early = bar('{$early->id}');
            return {
                noStartLeft: (noStart.left - track.left) / track.width,
                earlyLeft: (early.left - track.left) / track.width,
            };
        })()
    JS);

    expect($fractions['earlyLeft'])->toBeGreaterThan(-0.02);
    expect($fractions['earlyLeft'])->toBeLessThan(0.02);
    expect($fractions['noStartLeft'])->toBeGreaterThan(1 / 6 - 0.02);
    expect($fractions['noStartLeft'])->toBeLessThan(1 / 6 + 0.02);

    $page->assertNoSmoke();
});

it('stacks done, in progress and backlog segments per milestone, cancelled excluded', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'project' => $project, 'statuses' => $statuses] = seedMilestoneHealthScenario();

    $stacked = CreateMilestone::run($project, [
        'title' => 'Stacked scope',
        'start_date' => now()->subDays(10)->toDateString(),
        'target_date' => now()->addDays(10)->toDateString(),
    ], $owner);

    // 4 done, 2 in progress, 3 backlog — and 1 cancelled, out of the stack.
    foreach (range(1, 4) as $index) {
        attachIssueToHealthMilestone($workspace, $project, $stacked, $statuses, 'done', "Done {$index}", $owner);
    }
    foreach (range(1, 2) as $index) {
        attachIssueToHealthMilestone($workspace, $project, $stacked, $statuses, 'in_progress', "In progress {$index}", $owner);
    }
    foreach (range(1, 3) as $index) {
        attachIssueToHealthMilestone($workspace, $project, $stacked, $statuses, 'backlog', "Backlog {$index}", $owner);
    }
    attachIssueToHealthMilestone($workspace, $project, $stacked, $statuses, 'cancelled', 'Cancelled one', $owner);

    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    $page->assertVisible('[data-test="milestone-health-progress"]');

    $bar = "[data-test='milestone-progress-bar'][data-milestone-id='{$stacked->id}']";

    // Three segments — the cancelled ticket is out of the stack.
    $page->assertCount($bar.' [data-test="milestone-progress-segment"]', 3);
    $page->assertMissing($bar.' [data-category="cancelled"]');

    // The segment widths follow the 4 / 2 / 3 ticket proportions.
    $widths = $page->script(<<<JS
        (() => {
            const bar = document.querySelector("{$bar}").getBoundingClientRect();
            const width = (category) => document.querySelector("[data-test='milestone-progress-segment'][data-category='" + category + "']").getBoundingClientRect().width;
            return {
                done: width('done') / bar.width,
                in_progress: width('in_progress') / bar.width,
                backlog: width('backlog') / bar.width,
            };
        })()
    JS);

    expect($widths['done'])->toBeGreaterThan(4 / 9 - 0.02);
    expect($widths['done'])->toBeLessThan(4 / 9 + 0.02);
    expect($widths['in_progress'])->toBeGreaterThan(2 / 9 - 0.02);
    expect($widths['in_progress'])->toBeLessThan(2 / 9 + 0.02);
    expect($widths['backlog'])->toBeGreaterThan(3 / 9 - 0.02);
    expect($widths['backlog'])->toBeLessThan(3 / 9 + 0.02);

    // Each segment carries its count.
    $page->assertSeeIn($bar.' [data-category="done"]', '4');
    $page->assertSeeIn($bar.' [data-category="in_progress"]', '2');
    $page->assertSeeIn($bar.' [data-category="backlog"]', '3');

    $page->assertNoSmoke();
});

it('shows the cancelled tally in the real pace and flips the badge when the scope is delivered', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'project' => $project, 'statuses' => $statuses] = seedMilestoneHealthScenario();

    // Delivered scope: target yesterday, not closed, one done + one
    // cancelled → achieved, the real cell carries the tally.
    $delivered = CreateMilestone::run($project, [
        'title' => 'Scope delivered',
        'target_date' => now()->subDay()->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $delivered, $statuses, 'done', 'Done issue', $owner);
    attachIssueToHealthMilestone($workspace, $project, $delivered, $statuses, 'cancelled', 'Cancelled issue', $owner);

    // Control: one done + one open, target a month ahead → no tally.
    $open = CreateMilestone::run($project, [
        'title' => 'Still open',
        'target_date' => now()->addMonth()->toDateString(),
    ], $owner);
    attachIssueToHealthMilestone($workspace, $project, $open, $statuses, 'done', 'Done 2', $owner);
    attachIssueToHealthMilestone($workspace, $project, $open, $statuses, 'backlog', 'Open issue', $owner);

    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    $deliveredRow = "[data-test='milestone-health-row'][data-milestone-id='{$delivered->id}']";
    $page->assertSeeIn($deliveredRow.' [data-test="milestone-health-badge"]', 'Achieved');
    $page->assertSeeIn($deliveredRow, '50% · 1 cancelled');

    $openRow = "[data-test='milestone-health-row'][data-milestone-id='{$open->id}']";
    $page->assertSeeIn($openRow, '50%');
    $page->assertDontSeeIn($openRow, '· 1 cancelled');

    $page->assertNoSmoke();
});

it('creates a milestone from the tab, attaches an issue, shows it in the late panel and links to its fiche', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'project' => $project] = seedMilestoneHealthScenario();
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/milestones');

    // Creation through the Échéances tab: target date yesterday.
    $page->click('@milestone-create-open');
    $page->fill('@milestone-title', 'Sprint 0');
    $page->fill('@milestone-target', now()->subDay()->toDateString());
    $page->click('[data-test="form-dialog-submit"]');
    $page->waitForEvent('networkidle');
    $page->assertSee('Milestone created.');

    app(WorkspaceContext::class)->set($workspace);
    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => 'Attach me',
    ]);

    // Attachment from the issue fiche.
    $issuePage = visit('/issues/'.$issue->id);
    $issuePage->click('@milestone-dialog-open');
    $issuePage->click('@milestone-select');
    $issuePage->click('[role="option"]:has-text("Sprint 0")');
    $issuePage->click('@milestone-submit');
    $issuePage->waitForEvent('networkidle');
    $issuePage->assertSeeIn('@issue-milestone', 'Sprint 0');

    app(WorkspaceContext::class)->set($workspace);
    $milestone = $project->milestones()->where('title', 'Sprint 0')->firstOrFail();

    // Health: the row carries the Missed badge and the late panel lists Sprint 0.
    $healthPage = visit('/projects/'.$project->id.'/health');
    $healthPage->assertSeeIn("[data-test='milestone-health-row'][data-milestone-id='{$milestone->id}'] [data-test='milestone-health-badge']", 'Missed');
    $healthPage->assertSeeIn("[data-test='late-milestones'] [data-test='late-milestone-row'][data-milestone-id='{$milestone->id}']", 'Sprint 0');

    // The row title links to the milestone fiche.
    $healthPage->click("[data-test='milestone-health-row'][data-milestone-id='{$milestone->id}'] a:has-text('Sprint 0')");
    $healthPage->waitForEvent('networkidle');
    $healthPage->assertPathIs('/milestones/'.$milestone->id);

    $healthPage->assertNoSmoke();
});

it('shows the empty state when the project has no milestone', function () {
    ['owner' => $owner, 'project' => $project] = seedMilestoneHealthScenario();
    $this->actingAs($owner);

    $page = visit('/projects/'.$project->id.'/health');

    $page->assertSeeIn('[data-test="milestone-health-empty"]', 'No milestone yet.');
    $page->assertNotPresent('[data-test="milestone-health-row"]');
    $page->assertNotPresent('[data-test="late-milestones"]');

    $page->assertNoSmoke();
});

it('shows a guest only the my-workload view and the read-only milestones tab', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'project' => $project] = seedMilestoneHealthScenario();

    $guest = User::factory()->create();
    Membership::create([
        'user_id' => $guest->id,
        'workspace_id' => $workspace->id,
        'role' => 'guest',
    ]);
    ProjectMember::create([
        'project_id' => $project->id,
        'user_id' => $guest->id,
        'role' => 'guest',
    ]);

    // A milestone for the guest to see in the tab (created by the owner).
    CreateMilestone::run($project, [
        'title' => 'Guest visible milestone',
        'target_date' => now()->addMonth()->toDateString(),
    ], $owner);

    $this->actingAs($guest);

    $page = visit('/projects/'.$project->id.'/health');
    $page->assertVisible('@my-workload');
    $page->assertNotPresent('[data-test="milestone-health-section"]');
    $page->assertNotPresent('[data-test="milestone-health-badge"]');
    $page->assertNotPresent('[data-test="late-milestones"]');

    // The milestones tab stays read-only: the milestone is visible, no create button.
    $milestonesPage = visit('/projects/'.$project->id.'/milestones');
    $milestonesPage->assertSee('Guest visible milestone');
    $milestonesPage->assertNotPresent('@milestone-create-open');

    $milestonesPage->assertNoSmoke();
});
