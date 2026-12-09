<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Project;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class IssuesPageFilterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace, 2: Project, 3: array<string, Status>}
     */
    private function setUpIssuesPage(string $projectName = 'Site vitrine'): array
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        $project = CreateProject::run($workspace, $owner, ['name' => $projectName]);

        $statuses = [];
        foreach ($workspace->statuses as $status) {
            $statuses[$status->category->value] = $status;
        }

        return [$owner, $workspace, $project, $statuses];
    }

    public function test_issues_page_keeps_valid_filter_values(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setUpIssuesPage();

        $teammate = User::factory()->create();
        $match = CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Alpha task',
            'status_id' => $statuses['done']->id,
            'priority' => 'high',
        ]);
        $match->assignees()->attach($teammate);
        CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Beta task',
            'status_id' => $statuses['backlog']->id,
        ]);

        // Valid values ride through the sanitizers untouched: the list still
        // filters exactly as before.
        $this->actingAs($owner)
            ->get(route('issues.index', [
                'project' => $project->id,
                'assignee' => (string) $teammate->id,
                'q' => 'Alpha',
                'category' => 'done',
                'priority' => 'high',
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('issues', 1)
                ->where('issues.0.title', 'Alpha task'));
    }

    public function test_issues_page_ignores_non_numeric_and_unknown_filter_values(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setUpIssuesPage();
        CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Alpha task',
            'status_id' => $statuses['backlog']->id,
        ]);

        // A non-numeric assignee and unknown enum values are ignored silently:
        // the full list stays whole, and no malformed value rides the payload.
        $this->actingAs($owner)
            ->get(route('issues.index', ['assignee' => 'abc', 'category' => 'nope', 'priority' => 'nope']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', [])
                ->has('issues', 1));
    }

    public function test_issues_page_ignores_array_filter_values(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setUpIssuesPage();
        CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Alpha task',
            'status_id' => $statuses['backlog']->id,
        ]);

        // Array-valued params are malformed input: they must not leak into
        // the filters payload, nor filter the list.
        $this->actingAs($owner)
            ->get(route('issues.index', ['project' => ['abc'], 'assignee' => ['x'], 'q' => ['y']]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', [])
                ->has('issues', 1));
    }

    public function test_issues_page_ignores_invalid_view_values(): void
    {
        [$owner, $workspace, $project, $statuses] = $this->setUpIssuesPage();
        CreateIssue::run($workspace, [
            'project_id' => $project->id,
            'title' => 'Alpha task',
            'status_id' => $statuses['backlog']->id,
        ]);

        // An unknown view mode falls back to the list instead of rendering a
        // shell without any issues, and never rides the filters payload.
        $this->actingAs($owner)
            ->get(route('issues.index', ['view' => 'gallery']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('view', 'list')
                ->where('filters', [])
                ->has('issues', 1));

        // Array-valued view is malformed input: same silent fallback.
        $this->actingAs($owner)
            ->get(route('issues.index', ['view' => ['kanban']]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('view', 'list')
                ->where('filters', [])
                ->has('issues', 1));
    }
}
