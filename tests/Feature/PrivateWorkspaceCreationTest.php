<?php

namespace Tests\Feature;

use App\Actions\Auth\CreateApiToken;
use App\Actions\Workspaces\CreateWorkspace;
use App\Mcp\Servers\TaskrServer;
use App\Mcp\Tools\CreateWorkspace as CreateWorkspaceTool;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Concerns\PrivateInstance;
use Tests\TestCase;

/**
 * Workspace creation on a private instance is reserved to instance
 * administrators, on every entry point (web, agents) — including tokens
 * issued before the mode was set. The workspaces an ordinary account
 * already owns stay untouched and accessible.
 */
class PrivateWorkspaceCreationTest extends TestCase
{
    use PrivateInstance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        TestResponse::macro('payload', function (): array {
            /** @var TestResponse $this */
            return $this->response->toArray()['result']['structuredContent'] ?? [];
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: Workspace}
     */
    private function ownerWithWorkspace(array $attributes = []): array
    {
        $owner = User::factory()->create($attributes);
        $workspace = CreateWorkspace::run($owner, ['name' => 'Studio Nova']);

        return [$owner, $workspace];
    }

    private function bearerToken(User $user): string
    {
        $newToken = CreateApiToken::run($user, ['name' => 'tests']);

        return explode('|', $newToken->plainTextToken, 2)[1];
    }

    /**
     * @return array<string, mixed>
     */
    private function callCreateWorkspaceOverHttp(User $user, string $name): array
    {
        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'create_workspace', 'arguments' => ['name' => $name]],
        ], ['Authorization' => 'Bearer '.$this->bearerToken($user)])->assertOk();

        return asArray($response->json('result'));
    }

    public function test_an_ordinary_account_cannot_create_a_workspace_from_the_web(): void
    {
        [$owner] = $this->ownerWithWorkspace();

        $this->actingAs($owner)
            ->from('/projects')
            ->post('/workspaces', ['name' => 'Not mine to open'])
            ->assertForbidden();

        $this->assertDatabaseMissing('workspaces', ['name' => 'Not mine to open']);
        $this->assertFalse($owner->canCreateWorkspace());
    }

    public function test_an_instance_admin_creates_a_workspace_from_the_web(): void
    {
        [$admin] = $this->ownerWithWorkspace(['is_instance_admin' => true]);

        $response = $this->actingAs($admin)->post('/workspaces', ['name' => 'Second space']);

        $workspace = Workspace::where('name', 'Second space')->firstOrFail();

        $response->assertRedirect(route('home'));
        $response->assertSessionHas('workspace_id', $workspace->id);

        $this->assertTrue($workspace->hasOwner($admin));
    }

    public function test_an_ordinary_account_cannot_create_a_workspace_through_mcp(): void
    {
        [$owner] = $this->ownerWithWorkspace();

        $result = $this->callCreateWorkspaceOverHttp($owner, 'Agent-made');

        $this->assertTrue($result['isError']);
        $this->assertSame('forbidden', asArray($result['structuredContent'])['error']);
        $this->assertDatabaseMissing('workspaces', ['name' => 'Agent-made']);
    }

    public function test_an_instance_admin_creates_a_workspace_through_mcp(): void
    {
        [$admin] = $this->ownerWithWorkspace(['is_instance_admin' => true]);

        $result = $this->callCreateWorkspaceOverHttp($admin, 'Agent-made');

        $this->assertFalse((bool) ($result['isError'] ?? false));
        $workspace = asArray(asArray($result['structuredContent'])['workspace']);
        $this->assertSame('Agent-made', $workspace['name']);
        $this->assertSame('owner', $workspace['role']);
        $this->assertDatabaseHas('workspaces', ['id' => $workspace['id'], 'name' => 'Agent-made']);
    }

    public function test_the_in_process_agent_tool_refuses_an_ordinary_account(): void
    {
        $owner = User::factory()->create();

        $refusal = TaskrServer::actingAs($owner)
            ->tool(CreateWorkspaceTool::class, ['name' => 'Agent-made'])
            ->assertHasErrors()
            ->payload();

        $this->assertSame('forbidden', $refusal['error']);
        $this->assertDatabaseCount('workspaces', 0);
    }

    public function test_the_switcher_entry_is_offered_to_instance_admins_only(): void
    {
        [$owner, $workspace] = $this->ownerWithWorkspace();
        app(WorkspaceContext::class)->set($workspace);

        $this->actingAs($owner)
            ->get('/projects')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.canCreateWorkspace', false)
                ->where('auth.user.isInstanceAdmin', false));

        $admin = User::factory()->instanceAdmin()->create();
        Membership::create(['user_id' => $admin->id, 'workspace_id' => $workspace->id, 'role' => 'member']);

        $this->actingAs($admin)
            ->get('/projects')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.canCreateWorkspace', true)
                ->where('auth.user.isInstanceAdmin', true));
    }

    public function test_the_workspaces_of_an_ordinary_account_stay_accessible(): void
    {
        [$owner, $workspace] = $this->ownerWithWorkspace();

        $this->actingAs($owner)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Home/home-page')
            ->where('workspace.id', $workspace->id)
            ->where('workspace.role', 'owner'));

        $this->actingAs($owner)->get('/projects')->assertOk();
        $this->actingAs($owner)->get('/settings/members')->assertOk();
    }
}
