<?php

namespace Tests\Feature;

use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\WorkspaceRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\PrivateInstance;
use Tests\TestCase;

/**
 * Invitations on a private instance follow the unchanged rule: the Owner
 * of the workspace invites — instance administrator or not. The instance
 * administrator role grants no access to the workspaces its account is
 * not a member of.
 */
class PrivateInvitationsTest extends TestCase
{
    use PrivateInstance;
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $ownerAttributes
     * @return array{0: User, 1: Workspace}
     */
    private function workspaceOwnedBy(array $ownerAttributes = []): array
    {
        $owner = User::factory()->create($ownerAttributes);
        $workspace = CreateWorkspace::run($owner, ['name' => 'Studio Nova']);

        return [$owner, $workspace];
    }

    private function inviteRoute(Workspace $workspace): string
    {
        return route('workspaces.invite', $workspace);
    }

    public function test_an_ordinary_owner_invites(): void
    {
        [$owner, $workspace] = $this->workspaceOwnedBy();

        $this->actingAs($owner)
            ->post($this->inviteRoute($workspace), ['email' => 'peer@test.dev'])
            ->assertRedirect();

        $this->assertDatabaseHas('invitations', ['workspace_id' => $workspace->id, 'email' => 'peer@test.dev']);
    }

    public function test_an_instance_admin_owner_invites(): void
    {
        [$admin, $workspace] = $this->workspaceOwnedBy(['is_instance_admin' => true]);

        $this->actingAs($admin)
            ->post($this->inviteRoute($workspace), ['email' => 'peer@test.dev'])
            ->assertRedirect();

        $this->assertDatabaseHas('invitations', ['workspace_id' => $workspace->id, 'email' => 'peer@test.dev']);
    }

    public function test_a_member_does_not_invite(): void
    {
        [$owner, $workspace] = $this->workspaceOwnedBy();

        $member = User::factory()->create();
        Membership::create(['user_id' => $member->id, 'workspace_id' => $workspace->id, 'role' => 'member']);

        $this->actingAs($member)
            ->post($this->inviteRoute($workspace), ['email' => 'peer@test.dev'])
            ->assertForbidden();

        $this->assertDatabaseMissing('invitations', ['email' => 'peer@test.dev']);
    }

    public function test_an_instance_admin_who_is_not_a_member_does_not_invite(): void
    {
        [$owner, $workspace] = $this->workspaceOwnedBy();
        $admin = User::factory()->instanceAdmin()->create();

        $this->actingAs($admin)
            ->post($this->inviteRoute($workspace), ['email' => 'peer@test.dev'])
            ->assertForbidden();

        $this->actingAs($admin)->get(route('settings.members', $workspace))->assertForbidden();
        $this->assertDatabaseMissing('invitations', ['email' => 'peer@test.dev']);
    }

    public function test_the_invited_person_accepts_as_on_a_public_instance(): void
    {
        [$owner, $workspace] = $this->workspaceOwnedBy();
        app(WorkspaceContext::class)->set($workspace);

        $invitation = Invitation::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'email' => 'peer@test.dev',
            'token' => Str::random(64),
            'expires_at' => now()->addDays(7),
        ]);

        $peer = User::factory()->create(['email' => 'peer@test.dev']);

        $this->actingAs($peer)
            ->get("/invitations/{$invitation->token}/accept")
            ->assertRedirect(route('home'));

        app(WorkspaceContext::class)->set($workspace);

        $this->assertSame(WorkspaceRole::Member, $workspace->fresh()->roleOf($peer));
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }
}
