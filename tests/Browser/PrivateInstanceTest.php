<?php

use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Str;
use Tests\Concerns\PrivateInstance;

uses(PrivateInstance::class);

it('hides the sign-up tab once the instance has an account', function () {
    User::factory()->create();

    $page = visit('/login');

    $page->assertSee('Welcome back')
        ->assertDontSee('Sign up')
        ->assertMissing('[data-test="login-signup-tab"]')
        ->assertNoSmoke();
});

it('registers the first account, which becomes administrator, then closes the sign-up', function () {
    expect(User::query()->count())->toBe(0);

    $page = visit('/login');

    // Bootstrap window: as long as the instance has no account, the sign-up is offered.
    $page->assertSee('Sign up')
        ->assertPresent('[data-test="login-signup-tab"]');

    $page->navigate('/register')
        ->fill('name', 'Alice')
        ->fill('email', 'alice@example.com')
        ->fill('password', 'password')
        ->fill('password_confirmation', 'password')
        ->fill('workspace_name', 'Studio')
        ->press('Register');

    $page->assertPathIs('/')
        ->assertSee('Studio')
        ->assertNoSmoke();

    $alice = User::where('email', 'alice@example.com')->firstOrFail();

    expect($alice->isInstanceAdmin())->toBeTrue();

    // The administrator gets the workspace creation entry.
    $page->navigate('/projects')
        ->click('Studio')
        ->assertSee('Create workspace…');

    // First account created: the public sign-up is closed.
    $page->navigate('/projects')
        ->click('Alice')
        ->click('Log out');

    $page->assertPathIs('/login')
        ->assertDontSee('Sign up')
        ->assertMissing('[data-test="login-signup-tab"]')
        ->assertNoSmoke();
});

it('offers the workspace creation entry to the instance administrator only', function () {
    [$owner] = setupBrowserWorkspace();
    $this->actingAs($owner);

    $page = visit('/projects');

    $page->click('WS')
        ->assertDontSee('Create workspace')
        ->assertMissing('[data-test="workspace-switcher-create"]')
        ->assertNoSmoke();
});

it('lets an instance administrator create a workspace from the switcher', function () {
    [$admin] = setupBrowserWorkspace();
    $admin->forceFill(['is_instance_admin' => true])->save();
    $this->actingAs($admin);

    $page = visit('/projects');

    $page->click('WS')
        ->click('Create workspace…')
        ->fill('new-workspace-name', 'Second space')
        ->click('button[type="submit"]');

    $page->assertPathIs('/')
        ->assertSee('Second space')
        ->assertNoSmoke();

    expect(Workspace::where('name', 'Second space')->exists())->toBeTrue();
});

it('lets a person without account create it from the invitation and join the workspace', function () {
    [, $workspace] = setupBrowserWorkspace();
    $invitation = Invitation::withoutWorkspaceScope()->create([
        'workspace_id' => $workspace->id,
        'email' => 'newcomer@example.com',
        'token' => Str::random(64),
        'expires_at' => now()->addDays(7),
    ]);

    $page = visit("/invitations/{$invitation->token}/accept");

    $page->assertSee('Accept the invitation')
        ->click('Create your account');

    // The address is the invitation's, read-only; the person only chooses
    // a name and a password.
    $page->assertPathIs("/invitations/{$invitation->token}/register")
        ->assertValue('#email', 'newcomer@example.com')
        ->fill('name', 'Newcomer')
        ->fill('password', 'password')
        ->fill('password_confirmation', 'password')
        ->press('Create my account and join');

    $page->assertPathIs('/')
        ->assertSee('WS')
        ->assertNoSmoke();

    $newcomer = User::where('email', 'newcomer@example.com')->firstOrFail();

    app(WorkspaceContext::class)->set($workspace);

    expect($newcomer->isInstanceAdmin())->toBeFalse()
        ->and($newcomer->memberships()->where('workspace_id', $workspace->id)->exists())->toBeTrue()
        ->and($newcomer->memberships()->count())->toBe(1)
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('shows a clean screen to an account without workspace and lets it log out', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $page = visit('/');

    $page->assertSee('No workspace yet')
        ->assertSee($user->email)
        ->assertMissing('[data-test="no-workspace-create-form"]')
        ->assertNoSmoke();

    $page->click('Log out');

    $page->assertPathIs('/login');
});

it('lets an instance administrator without workspace create one from that screen', function () {
    $admin = User::factory()->instanceAdmin()->create();
    $this->actingAs($admin);

    $page = visit('/');

    $page->assertSee('No workspace yet')
        ->fill('#workspace-name', 'First space')
        ->click('[data-test="no-workspace-create-submit"]');

    $page->assertPathIs('/')
        ->assertSee('First space')
        ->assertNoSmoke();

    expect(Workspace::where('name', 'First space')->exists())->toBeTrue();
});
