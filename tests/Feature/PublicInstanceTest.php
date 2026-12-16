<?php

namespace Tests\Feature;

use App\Actions\Auth\CreateApiToken;
use App\Actions\Auth\RegisterUser;
use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A public instance (TASKR_INSTANCE_MODE=public) behaves exactly as before
 * the private mode existed: anyone signs up with a workspace, the sign-up
 * never closes, any account creates workspaces (web and agents). The only
 * addition — invisible here — is that the first account ever created is
 * the instance administrator. Regression pins of the public behaviour the
 * private mode must not alter.
 */
class PublicInstanceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function registrationPayload(string $email): array
    {
        return [
            'name' => 'Alice',
            'email' => $email,
            'password' => 'sup3r-secret-password',
            'password_confirmation' => 'sup3r-secret-password',
        ];
    }

    public function test_the_first_account_is_the_instance_administrator_and_the_sign_up_stays_open(): void
    {
        $this->post('/register', $this->registrationPayload('first@test.dev'))
            ->assertRedirect(route('home', absolute: false));

        $first = User::where('email', 'first@test.dev')->firstOrFail();
        $this->assertTrue($first->isInstanceAdmin());

        $this->post('/logout')->assertRedirect(route('login'));

        // The sign-up stays open once the instance has accounts.
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.canRegister', true));

        $this->post('/register', $this->registrationPayload('second@test.dev'))
            ->assertRedirect(route('home', absolute: false));

        $second = User::where('email', 'second@test.dev')->firstOrFail();
        $this->assertFalse($second->isInstanceAdmin());
        $this->assertSame($first->id, User::query()->where('is_instance_admin', true)->value('id'));
    }

    public function test_an_account_promoted_by_hand_is_not_demoted_by_a_later_registration(): void
    {
        $admin = User::factory()->instanceAdmin()->create();

        $newcomer = (new RegisterUser)->handle($this->registrationPayload('newcomer@test.dev'));

        $this->assertFalse($newcomer->isInstanceAdmin());
        $this->assertSame($admin->id, User::query()->where('is_instance_admin', true)->value('id'));
    }

    public function test_a_public_sign_up_succeeds_even_while_the_first_account_lock_is_held(): void
    {
        User::factory()->create();

        // The lock only serves the first-account window: held or not, it
        // must not gate the sign-ups that follow on a public instance.
        $held = Cache::lock(RegisterUser::FIRST_ACCOUNT_LOCK, 10);
        $this->assertTrue($held->get());

        try {
            $this->post('/register', $this->registrationPayload('late@test.dev'))
                ->assertRedirect(route('home', absolute: false));
        } finally {
            $held->release();
        }

        $this->assertDatabaseCount('users', 2);
        $this->assertFalse(User::where('email', 'late@test.dev')->firstOrFail()->isInstanceAdmin());
    }

    public function test_a_public_sign_up_on_an_instance_with_accounts_never_takes_the_first_account_lock(): void
    {
        User::factory()->create();

        // While the account is being created, the first-account lock must
        // stay free. The hook fires once, then stands down for the rest of
        // the worker.
        $lockWasFree = null;
        $armed = true;

        User::creating(function () use (&$lockWasFree, &$armed): void {
            if (! $armed) {
                return;
            }

            $armed = false;

            $lock = Cache::lock(RegisterUser::FIRST_ACCOUNT_LOCK, 10);
            $lockWasFree = $lock->get();
            $lock->release();
        });

        $this->post('/register', $this->registrationPayload('late@test.dev'))
            ->assertRedirect(route('home', absolute: false));

        $this->assertTrue($lockWasFree, 'A sign-up on an instance that already has accounts must not take the first-account lock.');
        $this->assertDatabaseCount('users', 2);
    }

    public function test_any_account_may_create_a_workspace_from_the_web(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)
            ->post('/workspaces', ['name' => 'Anyone'])
            ->assertRedirect(route('home'));

        $this->assertDatabaseHas('workspaces', ['name' => 'Anyone']);
    }

    public function test_any_account_may_create_a_workspace_through_mcp(): void
    {
        $owner = User::factory()->create();
        $newToken = CreateApiToken::run($owner, ['name' => 'tests']);

        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'create_workspace', 'arguments' => ['name' => 'Agent-made']],
        ], ['Authorization' => 'Bearer '.explode('|', $newToken->plainTextToken, 2)[1]])->assertOk();

        $result = asArray($response->json('result'));

        $this->assertFalse((bool) ($result['isError'] ?? false));
        $this->assertDatabaseHas('workspaces', ['name' => 'Agent-made']);
        $this->assertSame('owner', Workspace::where('name', 'Agent-made')->firstOrFail()->roleOf($owner)->value);
    }

    public function test_an_account_without_workspace_may_create_one_from_its_landing_screen(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/NoWorkspace/no-workspace-page')
                ->where('auth.canCreateWorkspace', true));

        $this->actingAs($user)
            ->post('/workspaces', ['name' => 'First space'])
            ->assertRedirect(route('home'));

        $this->assertDatabaseHas('workspaces', ['name' => 'First space']);
    }

    public function test_the_invitation_landing_keeps_its_ordinary_flow_without_the_bound_sign_up(): void
    {
        $owner = User::factory()->create();
        $workspace = CreateWorkspace::run($owner, ['name' => 'Studio Nova']);
        $invitation = Invitation::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'email' => 'newcomer@test.dev',
            'token' => Str::random(64),
            'expires_at' => now()->addDays(7),
        ]);

        $this->get("/invitations/{$invitation->token}/accept")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/AcceptInvitation/accept-invitation-page')
                ->where('invitation.registerUrl', null));

        // The bound sign-up does not exist here: both verbs hand over to the
        // ordinary one, which forwards the acceptance URL as return target.
        $expected = route('register', ['redirect' => "/invitations/{$invitation->token}/accept"], absolute: false);

        $this->get("/invitations/{$invitation->token}/register")->assertRedirect($expected);

        $this->post("/invitations/{$invitation->token}/register", [
            'name' => 'Newcomer',
            'password' => 'sup3r-secret-password',
            'password_confirmation' => 'sup3r-secret-password',
        ])->assertRedirect($expected);

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }
}
