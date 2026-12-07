<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * taskr:admin hands the instance administrator role over — grant and
 * revoke — and never leaves the instance without an administrator: on a
 * private instance that account is the only one able to open workspaces.
 */
class InstanceAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_command_grants_the_role(): void
    {
        User::factory()->instanceAdmin()->create();
        $peer = User::factory()->create(['name' => 'Peer', 'email' => 'peer@test.dev']);

        $this->artisan('taskr:admin', ['user' => 'peer@test.dev'])
            ->expectsOutputToContain('Peer (peer@test.dev) is now an instance administrator.')
            ->assertSuccessful();

        $this->assertTrue($peer->fresh()->isInstanceAdmin());
    }

    public function test_granting_ignores_the_case_of_the_address(): void
    {
        User::factory()->instanceAdmin()->create();
        $peer = User::factory()->create(['email' => 'Peer@Test.dev']);

        $this->artisan('taskr:admin', ['user' => 'peer@test.dev'])->assertSuccessful();

        $this->assertTrue($peer->fresh()->isInstanceAdmin());
    }

    public function test_the_command_accepts_a_numeric_id(): void
    {
        User::factory()->instanceAdmin()->create();
        $peer = User::factory()->create();

        $this->artisan('taskr:admin', ['user' => (string) $peer->id])->assertSuccessful();

        $this->assertTrue($peer->fresh()->isInstanceAdmin());
    }

    public function test_granting_to_an_administrator_already_is_a_no_op(): void
    {
        $admin = User::factory()->instanceAdmin()->create(['email' => 'admin@test.dev']);

        $this->artisan('taskr:admin', ['user' => 'admin@test.dev'])
            ->expectsOutputToContain('admin@test.dev is already an instance administrator.')
            ->assertSuccessful();

        $this->assertTrue($admin->fresh()->isInstanceAdmin());
    }

    public function test_the_command_revokes_the_role(): void
    {
        User::factory()->instanceAdmin()->create();
        $peer = User::factory()->instanceAdmin()->create(['name' => 'Peer', 'email' => 'peer@test.dev']);

        $this->artisan('taskr:admin', ['user' => 'peer@test.dev', '--revoke' => true])
            ->expectsOutputToContain('Peer (peer@test.dev) is no longer an instance administrator.')
            ->assertSuccessful();

        $this->assertFalse($peer->fresh()->isInstanceAdmin());
    }

    public function test_the_command_refuses_to_revoke_the_last_administrator(): void
    {
        $admin = User::factory()->instanceAdmin()->create(['email' => 'admin@test.dev']);
        User::factory()->create();

        $this->artisan('taskr:admin', ['user' => 'admin@test.dev', '--revoke' => true])
            ->expectsOutputToContain('Cannot revoke the last instance administrator')
            ->assertFailed();

        $this->assertTrue($admin->fresh()->isInstanceAdmin());
    }

    public function test_revoking_an_ordinary_account_fails(): void
    {
        User::factory()->instanceAdmin()->create();
        $peer = User::factory()->create(['email' => 'peer@test.dev']);

        $this->artisan('taskr:admin', ['user' => 'peer@test.dev', '--revoke' => true])
            ->expectsOutputToContain('peer@test.dev is not an instance administrator.')
            ->assertFailed();

        $this->assertFalse($peer->fresh()->isInstanceAdmin());
    }

    public function test_the_command_fails_on_an_unknown_account(): void
    {
        User::factory()->instanceAdmin()->create();

        $this->artisan('taskr:admin', ['user' => 'nobody@test.dev'])
            ->expectsOutputToContain('No account matches [nobody@test.dev].')
            ->assertFailed();

        $this->assertSame(1, User::query()->where('is_instance_admin', true)->count());
    }
}
