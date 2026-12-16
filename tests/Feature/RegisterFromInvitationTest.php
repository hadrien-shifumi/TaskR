<?php

namespace Tests\Feature;

use App\Actions\Projects\CreateProject;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\WorkspaceRole;
use App\Models\Invitation;
use App\Models\ProjectMember;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\PrivateInstance;
use Tests\TestCase;

/**
 * Accounts by invitation on a private instance: a person without account
 * creates theirs from a valid invitation link — the address is imposed by
 * the invitation, never typed — then joins the invited workspace. No
 * personal workspace, no other door in.
 */
class RegisterFromInvitationTest extends TestCase
{
    use PrivateInstance;
    use RefreshDatabase;

    private const PASSWORD = 'sup3r-secret-password';

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invitation(Workspace $workspace, array $attributes = []): Invitation
    {
        return Invitation::withoutWorkspaceScope()->create(array_merge([
            'workspace_id' => $workspace->id,
            'email' => 'newcomer@test.dev',
            'token' => Str::random(64),
            'expires_at' => now()->addDays(7),
        ], $attributes));
    }

    /**
     * @return array{0: User, 1: Workspace}
     */
    private function ownerWithWorkspace(): array
    {
        $owner = User::factory()->create(['name' => 'Camille Riva']);
        $workspace = CreateWorkspace::run($owner, ['name' => 'Studio Nova']);

        return [$owner, $workspace];
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function registrationPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Newcomer',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ], $overrides);
    }

    public function test_the_landing_offers_account_creation(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->get("/invitations/{$invitation->token}/accept")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/AcceptInvitation/accept-invitation-page')
                ->where('invitation.registerUrl', "/invitations/{$invitation->token}/register"));
    }

    public function test_the_registration_page_shows_the_address_imposed_by_the_invitation(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->get("/invitations/{$invitation->token}/register")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/RegisterFromInvitation/register-from-invitation-page')
                ->where('invitation.email', 'newcomer@test.dev')
                ->where('invitation.workspaceName', 'Studio Nova')
                ->where('invitation.acceptUrl', "/invitations/{$invitation->token}/accept"));
    }

    public function test_an_invited_person_creates_their_account_with_the_invitation_address_and_joins_the_workspace(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload())
            ->assertRedirect("/invitations/{$invitation->token}/accept");

        $this->assertAuthenticated();

        // The acceptance replays for the freshly authenticated account.
        $this->get("/invitations/{$invitation->token}/accept")
            ->assertRedirect(route('home', absolute: false))
            ->assertSessionHas('status');

        $user = User::where('email', 'newcomer@test.dev')->firstOrFail();

        $this->assertFalse($user->isInstanceAdmin());
        $this->assertSame(WorkspaceRole::Member, $workspace->fresh()->roleOf($user));
        $this->assertSame($workspace->id, $user->current_workspace_id);
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }

    public function test_an_invited_person_gets_no_personal_workspace(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload());
        $this->get("/invitations/{$invitation->token}/accept");

        $user = User::where('email', 'newcomer@test.dev')->firstOrFail();

        $this->assertSame(1, Workspace::query()->count(), 'The invited workspace remains the only one.');
        $this->assertSame([$workspace->id], $user->memberships()->pluck('workspace_id')->all());
        $this->assertFalse($user->canCreateWorkspace());
    }

    public function test_a_guest_invitation_lands_the_new_account_in_the_announced_project_team(): void
    {
        [$owner, $workspace] = $this->ownerWithWorkspace();
        app(WorkspaceContext::class)->set($workspace);
        $project = CreateProject::run($workspace, $owner, ['name' => 'Site vitrine']);

        $invitation = $this->invitation($workspace, ['role' => 'guest']);
        $invitation->attachScope([$project->id]);

        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload());
        $this->get("/invitations/{$invitation->token}/accept");

        // The acceptance route carries no workspace context: re-bind the
        // invited one so the scoped roster query resolves in the test.
        app(WorkspaceContext::class)->set($workspace);

        $user = User::where('email', 'newcomer@test.dev')->firstOrFail();

        $this->assertSame(WorkspaceRole::Guest, $workspace->fresh()->roleOf($user));
        $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'user_id' => $user->id, 'role' => 'member']);
        $this->assertSame(1, ProjectMember::query()->where('user_id', $user->id)->count());
    }

    public function test_a_submitted_address_other_than_the_invitation_one_is_refused_and_creates_no_account(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->from("/invitations/{$invitation->token}/register")
            ->post("/invitations/{$invitation->token}/register", $this->registrationPayload(['email' => 'someone.else@test.dev']))
            ->assertSessionHasErrors('email');

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
        $this->assertNull($invitation->fresh()->accepted_at);
    }

    public function test_an_invitation_whose_address_already_has_an_account_creates_nothing(): void
    {
        [$owner, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace, ['email' => $owner->email]);

        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload())
            ->assertSessionHasErrors('email');

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_a_double_submission_never_creates_a_second_account_for_the_address(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        // The race the pre-check cannot see: the same address lands in the
        // table between the check and the insert (a double submission). The
        // hook fires once, then stands down for the rest of the worker. It
        // writes inside the same transaction, so the twin rolls back with
        // it — in production the twin is the other request, already committed.
        $armed = true;

        User::creating(function (User $created) use (&$armed): void {
            if (! $armed || $created->email !== 'newcomer@test.dev') {
                return;
            }

            $armed = false;

            DB::table('users')->insert([
                'name' => 'Twin',
                'email' => $created->email,
                'password' => $created->password,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->from("/invitations/{$invitation->token}/register")
            ->post("/invitations/{$invitation->token}/register", $this->registrationPayload())
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('users', ['name' => 'Newcomer']);
        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_an_expired_invitation_creates_no_account(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace, ['expires_at' => now()->subHour()]);

        $this->get("/invitations/{$invitation->token}/register")->assertStatus(410);
        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload())->assertStatus(410);

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_an_accepted_invitation_creates_no_account(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace, ['accepted_at' => now()]);

        $this->get("/invitations/{$invitation->token}/register")->assertStatus(410);
        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload())->assertStatus(410);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_cancelled_invitation_creates_no_account(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);
        $invitation->delete();

        $this->get("/invitations/{$invitation->token}/register")->assertNotFound();
        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload())->assertNotFound();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_weak_password_creates_no_account(): void
    {
        [, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->post("/invitations/{$invitation->token}/register", $this->registrationPayload(['password' => 'short', 'password_confirmation' => 'short']))
            ->assertSessionHasErrors('password');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_an_authenticated_account_is_sent_away_from_the_registration_page(): void
    {
        [$owner, $workspace] = $this->ownerWithWorkspace();
        $invitation = $this->invitation($workspace);

        $this->actingAs($owner)->get("/invitations/{$invitation->token}/register")->assertRedirect(route('home', absolute: false));
    }
}
