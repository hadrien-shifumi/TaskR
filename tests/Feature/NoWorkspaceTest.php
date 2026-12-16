<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\PrivateInstance;
use Tests\TestCase;

/**
 * An account without any workspace — reachable on a private instance (an
 * invitation expiring between the sign-up and the acceptance, a member
 * removed from their only workspace, an administrator promoted by hand) —
 * gets a clean screen on the home: an explanation, a way out, and for an
 * instance administrator a way to open the first workspace.
 */
class NoWorkspaceTest extends TestCase
{
    use PrivateInstance;
    use RefreshDatabase;

    public function test_an_account_without_workspace_gets_a_dedicated_screen_on_the_home(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/NoWorkspace/no-workspace-page')
                ->where('auth.user.email', $user->email)
                ->where('auth.canCreateWorkspace', false));
    }

    public function test_an_ordinary_account_without_workspace_cannot_create_one(): void
    {
        User::factory()->instanceAdmin()->create();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/workspaces', ['name' => 'Not mine to open'])
            ->assertForbidden();

        $this->assertDatabaseMissing('workspaces', ['name' => 'Not mine to open']);
    }

    public function test_an_account_without_workspace_can_log_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/')
            ->post('/logout')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_an_instance_admin_without_workspace_creates_one_and_reaches_the_dashboard(): void
    {
        $admin = User::factory()->instanceAdmin()->create();

        $this->actingAs($admin)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/NoWorkspace/no-workspace-page')
                ->where('auth.canCreateWorkspace', true));

        $this->actingAs($admin)
            ->post('/workspaces', ['name' => 'First space'])
            ->assertRedirect(route('home'));

        $workspace = Workspace::where('name', 'First space')->firstOrFail();

        $this->assertTrue($workspace->hasOwner($admin));

        $this->actingAs($admin)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Home/home-page')
                ->where('workspace.id', $workspace->id));
    }
}
