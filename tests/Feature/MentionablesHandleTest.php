<?php

namespace Tests\Feature;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Presenters\Mentions\MentionPresenter;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The `mentionables` autocomplete contract promises `handle: string` for
 * every entry. Rows created while model events were bypassed (the demo
 * seeder) can still carry a null or blank handle: the presenter must hide
 * them instead of shipping a mentionable the client crashes on.
 */
class MentionablesHandleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function setupWorkspace(): array
    {
        $owner = User::factory()->create(['name' => 'Owner', 'handle' => 'owner']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'WS']);
        app(WorkspaceContext::class)->set($workspace);

        return [$owner, $workspace];
    }

    private function breakHandle(string $table, int|string $id, ?string $handle): void
    {
        // Raw write: the Eloquent hooks would regenerate the handle, while
        // the broken rows in real installations were written without one.
        DB::table($table)->where('id', $id)->update(['handle' => $handle]);
    }

    /**
     * The mentionables prop is deferred: payload assertions ask for a
     * partial reload requesting it, exactly like the client does after
     * the first paint.
     *
     * @return array<string, string>
     */
    private function partialMentionables(): array
    {
        return [
            'X-Inertia-Partial-Component' => 'Home/home-page',
            'X-Inertia-Partial-Data' => 'mentionables',
        ];
    }

    public function test_mentionables_excludes_projects_without_a_usable_handle(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $healthy = CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);
        $nullHandle = CreateProject::run($workspace, $owner, ['name' => 'Projet Fantôme']);
        $blankHandle = CreateProject::run($workspace, $owner, ['name' => 'Projet Blanc']);
        $this->breakHandle('projects', $nullHandle->id, null);
        $this->breakHandle('projects', $blankHandle->id, '   ');

        $mentionables = MentionPresenter::mentionables($workspace, $owner);

        $projects = array_filter($mentionables, fn (array $entry): bool => $entry['type'] === 'project');
        $handles = array_column($projects, 'handle');

        $this->assertContains('site-vitrine', $handles);
        $this->assertNotContains(null, $handles);
        $this->assertNotContains('', $handles);
        $this->assertCount(1, $projects);
    }

    public function test_mentionables_excludes_users_without_a_usable_handle(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $healthy = User::factory()->create(['name' => 'Alice', 'handle' => 'alice']);
        Membership::create(['user_id' => $healthy->id, 'workspace_id' => $workspace->id, 'role' => 'member']);
        $broken = User::factory()->create(['name' => 'Bob']);
        Membership::create(['user_id' => $broken->id, 'workspace_id' => $workspace->id, 'role' => 'member']);
        $this->breakHandle('users', $broken->id, null);

        $mentionables = MentionPresenter::mentionables($workspace, $owner);

        $users = array_filter($mentionables, fn (array $entry): bool => $entry['type'] === 'user');
        $handles = array_column($users, 'handle');

        $this->assertContains('alice', $handles);
        $this->assertContains('owner', $handles);
        $this->assertNotContains(null, $handles);
        $this->assertCount(2, $users);
    }

    public function test_the_shared_mentionables_prop_keeps_valid_projects_with_their_handle(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        CreateProject::run($workspace, $owner, ['name' => 'Site Vitrine']);

        $this->actingAs($owner)
            ->get(route('home'), $this->partialMentionables())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('mentionables')
                ->where('mentionables.0.type', 'user')
                ->has('mentionables.1', fn (AssertableInertia $project) => $project
                    ->where('type', 'project')
                    ->where('handle', 'site-vitrine')
                    ->etc()));
    }

    public function test_the_shared_mentionables_prop_drops_the_broken_project(): void
    {
        [$owner, $workspace] = $this->setupWorkspace();
        $ghost = CreateProject::run($workspace, $owner, ['name' => 'Projet Fantôme']);
        $this->breakHandle('projects', $ghost->id, null);

        $this->actingAs($owner)
            ->get(route('home'), $this->partialMentionables())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('mentionables', 1)
                ->where('mentionables.0.type', 'user'));
    }
}
