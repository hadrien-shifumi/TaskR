<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\SetAssignees;
use App\Actions\Projects\CreateProject;
use App\Actions\TimeTracking\CreateTimeEntry;
use App\Actions\TimeTracking\SetIssueEstimate;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Feature');
uses(TestCase::class, RefreshDatabase::class)->in('Browser');

/**
 * Browser suite guard: a live Vite dev server leaves a public/hot file, and the
 * in-process HTTP server then serves the dev assets instead of public/build —
 * unbundled modules where import.meta.env.PROD is false, so build-only
 * behaviour (the PWA service worker registration) silently disappears and the
 * suite fails behind opaque 5s timeouts. Fail fast with an actionable message
 * instead. Covered by tests/Unit/ViteHotFileGuardTest.php.
 *
 * @param  string|null  $hotPath  Override for tests; defaults to public/hot.
 */
function ensureBuiltAssetsForBrowserSuite(?string $hotPath = null): void
{
    $hotPath ??= public_path('hot');

    if (! file_exists($hotPath)) {
        return;
    }

    Assert::fail(
        'A Vite dev server is running (public/hot exists): the Browser suite must run against the built assets (npm run build). '
        .'A dev server serves unbundled assets where import.meta.env.PROD is false, silently disabling build-only behaviour '
        .'such as the service worker registration. Stop the dev server or delete public/hot, then re-run.',
    );
}

// Every browser test starts from the built assets or fails immediately.
// NB: hooks must be scoped through uses()->in()->beforeEach() — a plain
// beforeEach(...)->in() silently registers an unscoped hook with a bogus
// higher-order proxy, it does NOT filter by directory.
uses()->in('Browser')->beforeEach(function (): void {
    ensureBuiltAssetsForBrowserSuite();
});

/**
 * A loosely typed payload — page props, JSON answers — narrowed to the
 * array the caller knows it holds, checked at runtime.
 *
 * @return array<array-key, mixed>
 */
function asArray(mixed $value): array
{
    Assert::assertTrue(is_array($value), 'Expected an array, got '.get_debug_type($value));

    return $value;
}

/**
 * Shared Browser selector: any row of the issues list (list, table and
 * saved-view renders alike). Declared once here — two test files used to
 * declare it locally, and the duplicate global constant aborted parallel
 * (ParaTest) runs, which load every test file of a worker in one process
 * after Laravel's error handler is armed.
 */
const ISSUE_ROWS = '[data-test^="issue-row-"]';

/**
 * Browser fixture: an owner with a workspace (optionally a project), mirroring
 * the `setupWorkspace()` pattern of the feature suites. Binds the workspace
 * context in the test process so domain actions run as objects and relation
 * queries resolve, re-binding it is the caller's job after `visit()` calls.
 *
 * Returns [user, workspace] without a project, [user, workspace, project]
 * with one.
 *
 * @return array{0: User, 1: Workspace, 2?: Project}
 */
function setupBrowserWorkspace(bool $withProject = false): array
{
    $owner = User::factory()->create();
    $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
    app(WorkspaceContext::class)->set($workspace);

    if (! $withProject) {
        return [$owner, $workspace];
    }

    $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

    return [$owner, $workspace, $project];
}

/**
 * Browser fixture seeding a project for the project-health scenarios:
 * 3 backlog, 2 in progress (one overdue), 4 done, 1 cancelled → 40% complete
 * (done only over the total); 10h estimated / 8h logged on open issues → 80%
 * consumption over open work (D1's 100h/100h stay excluded); target date
 * passed → late.
 */
function seedProjectWithHealth(Workspace $workspace, User $owner): Project
{
    app(WorkspaceContext::class)->set($workspace);

    $project = CreateProject::run($workspace, $owner, [
        'name' => 'Refonte site vitrine',
        'target_date' => now()->subDay()->toDateString(),
    ]);

    $statuses = Status::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->keyBy(fn (Status $status) => $status->category->value);

    $issue = fn (string $title, Status $status, array $extra = []) => CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => $title,
        'status_id' => $status->id,
        ...$extra,
    ]);

    $backlog = [
        $issue('B1', $statuses['backlog']),
        $issue('B2', $statuses['backlog']),
        $issue('B3', $statuses['backlog']),
    ];

    $inProgress = [
        $issue('IP1', $statuses['in_progress'], ['due_date' => now()->subWeek()->toDateString()]),
        $issue('IP2', $statuses['in_progress']),
    ];

    $done = [
        $issue('D1', $statuses['done']),
        $issue('D2', $statuses['done']),
        $issue('D3', $statuses['done']),
        $issue('D4', $statuses['done']),
    ];

    $issue('C1', $statuses['cancelled']);

    // Consumption ratio covers open work only: 4h + 6h estimated and
    // 4h + 4h logged on backlog/in_progress issues → 80%. D1 carries
    // 100h estimated / 100h logged and must stay excluded (done).
    SetIssueEstimate::run($done[0], 100.0);
    CreateTimeEntry::run($done[0], $owner, ['hours' => 100]);
    SetIssueEstimate::run($backlog[0], 4.0);
    CreateTimeEntry::run($backlog[0], $owner, ['hours' => 4]);
    SetIssueEstimate::run($inProgress[1], 6.0);
    CreateTimeEntry::run($inProgress[1], $owner, ['hours' => 4]);

    return $project;
}

/**
 * Adds a user to the project roster: a workspace member with a project
 * member line, the shape the team workload reads.
 */
function addProjectRosterMember(Workspace $workspace, Project $project, string $name): User
{
    $member = User::factory()->create(['name' => $name]);

    Membership::create([
        'user_id' => $member->id,
        'workspace_id' => $workspace->id,
        'role' => 'member',
    ]);

    ProjectMember::create([
        'project_id' => $project->id,
        'user_id' => $member->id,
        'role' => ProjectRole::Member->value,
    ]);

    return $member;
}

/**
 * Seeds one member's workload hours: an open issue assigned to them
 * carrying the estimate and the logged time the team workload chart
 * plots. Both aggregates read open work per assignee, so the issue must
 * stay in an open category.
 */
function seedWorkloadHours(Workspace $workspace, Project $project, User $user, string $title, float $estimatedHours, float $loggedHours): Issue
{
    $statuses = Status::withoutWorkspaceScope()
        ->where('workspace_id', $workspace->id)
        ->get()
        ->keyBy(fn (Status $status) => $status->category->value);

    $issue = CreateIssue::run($workspace, [
        'project_id' => $project->id,
        'title' => $title,
        'status_id' => $statuses['in_progress']->id,
    ]);

    SetAssignees::run($issue, [$user->id]);

    if ($estimatedHours > 0) {
        SetIssueEstimate::run($issue, $estimatedHours);
    }

    if ($loggedHours > 0) {
        CreateTimeEntry::run($issue, $user, ['hours' => $loggedHours]);
    }

    return $issue;
}

/**
 * Chart views registered in the project trends card, read from the registry
 * source (resources/js/components/project-trends-views.ts): view key =>
 * whether it is a time series (it then follows the period selector). The
 * rail renders exactly this list, so the health browser scenarios iterate
 * it — a view is covered the moment it is registered.
 *
 * @return array<string, bool>
 */
function registeredChartViews(): array
{
    $source = file_get_contents(resource_path('js/components/project-trends-views.ts'));

    preg_match_all('/\{\s*key:\s*\'([^\']+)\'[^}]*?timeSeries:\s*(true|false)/', (string) $source, $matches, PREG_SET_ORDER);

    $views = [];

    foreach ($matches as $match) {
        $views[$match[1]] = $match[2] === 'true';
    }

    Assert::assertSame(count($matches), substr_count((string) $source, 'key: \''), 'Every registered chart view declares a key and its timeSeries flag on one entry.');

    Assert::assertNotEmpty($views, 'The project trends card registers no chart view.');

    return $views;
}
