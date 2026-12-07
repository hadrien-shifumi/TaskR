<?php

namespace Tests\Feature;

use App\Actions\Auth\RegisterUser;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\PrivateInstance;
use Tests\TestCase;

/**
 * Sign-up on a private instance: the bootstrap window serves the very first
 * account — it becomes the instance administrator, with its workspace — then
 * the public sign-up closes (page, form and sign-up tab alike). Two
 * simultaneous sign-ups on an empty instance cannot both get through.
 */
class PrivateRegistrationTest extends TestCase
{
    use PrivateInstance;
    use RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function registrationPayload(string $email = 'alice@test.dev'): array
    {
        return [
            'name' => 'Alice',
            'email' => $email,
            'password' => 'sup3r-secret-password',
            'password_confirmation' => 'sup3r-secret-password',
            'workspace_name' => 'Studio Alice',
        ];
    }

    public function test_the_login_page_offers_sign_up_while_the_instance_has_no_account(): void
    {
        $this->get('/register')->assertOk();

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.canRegister', true));
    }

    public function test_the_login_page_hides_sign_up_once_an_account_exists(): void
    {
        User::factory()->create();

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.canRegister', false));
    }

    public function test_the_first_account_registers_becomes_instance_admin_and_gets_its_workspace(): void
    {
        $this->post('/register', $this->registrationPayload())
            ->assertRedirect(route('home', absolute: false));

        $user = User::where('email', 'alice@test.dev')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->isInstanceAdmin());
        $this->assertTrue($user->canCreateWorkspace());

        $workspace = Workspace::where('name', 'Studio Alice')->firstOrFail();
        $this->assertTrue($workspace->hasOwner($user));
    }

    public function test_public_registration_is_refused_on_get_once_an_account_exists(): void
    {
        User::factory()->create();

        $this->get('/register')->assertForbidden();
    }

    public function test_public_registration_is_refused_on_post_and_creates_no_account(): void
    {
        $existing = User::factory()->create();

        $this->from('/register')
            ->post('/register', $this->registrationPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('users', ['email' => 'alice@test.dev']);
        $this->assertDatabaseMissing('workspaces', ['name' => 'Studio Alice']);
        $this->assertGuest();

        // The existing account is untouched: it was not promoted by the attempt.
        $this->assertFalse($existing->fresh()->isInstanceAdmin());
    }

    public function test_the_domain_rule_refuses_a_registration_that_reached_it_after_the_first_account(): void
    {
        // authorize() passed while the instance was still empty, and the
        // first account committed in between: the rule is re-checked under
        // the lock, before any row is written.
        User::factory()->create();

        $this->expectException(AuthorizationException::class);

        RegisterUser::run($this->registrationPayload());
    }

    public function test_the_registration_critical_section_holds_a_lock(): void
    {
        // While the account is being created, a second registration must
        // not be able to enter the critical section.
        $secondEntrant = null;

        User::creating(function () use (&$secondEntrant): void {
            $secondEntrant = Cache::lock(RegisterUser::FIRST_ACCOUNT_LOCK, 10)->get();
        });

        $this->post('/register', $this->registrationPayload())
            ->assertRedirect(route('home', absolute: false));

        $this->assertFalse($secondEntrant, 'The registration lock must be held while the account is created.');
        $this->assertDatabaseCount('users', 1);

        // The lock is released once the registration is over.
        $this->assertTrue(Cache::lock(RegisterUser::FIRST_ACCOUNT_LOCK, 10)->get());
    }

    public function test_a_registration_that_cannot_take_the_lock_creates_no_account(): void
    {
        $held = Cache::lock(RegisterUser::FIRST_ACCOUNT_LOCK, 10);
        $this->assertTrue($held->get());

        try {
            $this->from('/register')
                ->post('/register', $this->registrationPayload())
                ->assertStatus(429);
        } finally {
            $held->release();
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('workspaces', 0);
        $this->assertGuest();
    }
}
