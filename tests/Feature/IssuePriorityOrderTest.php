<?php

namespace Tests\Feature;

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Issue;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IssuePriorityOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Alpha']);

        foreach (['high', 'none', 'urgent', 'low'] as $priority) {
            CreateIssue::run($workspace, ['project_id' => $project->id, 'title' => $priority, 'priority' => $priority]);
        }
    }

    #[Test]
    public function test_orders_by_priority_ascending_along_the_enum_order(): void
    {
        $this->assertSame(
            ['none', 'low', 'high', 'urgent'],
            Issue::query()->orderByPriority('asc')->pluck('title')->all(),
        );
    }

    #[Test]
    public function test_orders_by_priority_descending_most_urgent_first(): void
    {
        $this->assertSame(
            ['urgent', 'high', 'low', 'none'],
            Issue::query()->orderByPriority('desc')->pluck('title')->all(),
        );
    }
}
