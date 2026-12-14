<?php

use App\Enums\DigestFrequency;
use App\Models\NotificationPreference;
use App\Support\WorkspaceContext;

it('test_notification_preferences_page_shows_form_with_defaults', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $this->actingAs($owner);

    $page = visit('/settings/notifications');

    // No preference row yet: the presenter falls back to the opt-out
    // defaults (daily, 7 days, Europe/Paris) and the form renders them.
    $page->assertPresent('[data-test="notification-preferences-form"]')
        ->assertVisible('[data-test="notification-opt-in"]')
        ->assertNotChecked('[data-test="notification-opt-in"]')
        ->assertAttributeContains('[data-test="notification-opt-in"]', 'aria-checked', 'false')
        ->assertValue('[data-test="notification-threshold"]', '7')
        ->assertSeeIn('[data-test="notification-frequency"]', 'Daily')
        ->assertSeeIn('[data-test="notification-timezone"]', 'Europe/Paris');

    app(WorkspaceContext::class)->set($workspace);
    expect(NotificationPreference::query()->where('user_id', $owner->id)->exists())->toBeFalse();

    $page->assertNoSmoke();
});

it('test_user_can_opt_in_and_save_preferences', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    $this->actingAs($owner);

    $page = visit('/settings/notifications');

    $page->click('[data-test="notification-opt-in"]');
    $page->assertAttributeContains('[data-test="notification-opt-in"]', 'aria-checked', 'true');

    // Frequency: Base UI select, the option carries the translated label.
    $page->click('[data-test="notification-frequency"]')
        ->click('[role="option"]:has-text("Weekly")');

    $page->fill('[data-test="notification-threshold"]', '14');

    // Timezone: the list is long. Wait for the popup to render before typing:
    // a type-ahead key that lands before the popup opens takes the
    // closed-trigger path and commits the first match (Africa/Abidjan) while
    // force-mounting hidden options — the old click-then-type sequence raced
    // that under load and then clicked a never-visible hidden option.
    // Typing the full identifier in one go accumulates the type-ahead buffer
    // onto the exact option (per-character round trips could stall past the
    // 750ms buffer window under load); Enter commits the highlighted item.
    $page->click('[data-test="notification-timezone"]');
    $page->assertVisible('[role="option"]:has-text("Europe/Paris")');
    $page->typeSlowly('[data-test="notification-timezone"]', 'America/New_York', 50);
    $page->keys('[data-test="notification-timezone"]', 'Enter');
    // Enter commits the highlighted option but leaves the popup open; dismiss
    // it so the overlay no longer covers the save button.
    $page->keys('[data-test="notification-timezone"]', 'Escape');
    $page->assertSeeIn('[data-test="notification-timezone"]', 'America/New_York');

    // The confirmation flash proves the save round-trip landed before the
    // database is read.
    $page->click('[data-test="notification-save"]');
    $page->assertSee('Notification preferences saved.');

    app(WorkspaceContext::class)->set($workspace);
    $preference = NotificationPreference::query()
        ->where('user_id', $owner->id)
        ->firstOrFail();

    expect($preference->enabled)->toBeTrue()
        ->and($preference->frequency)->toBe(DigestFrequency::Weekly)
        ->and($preference->upcoming_threshold_days)->toBe(14)
        ->and($preference->timezone)->toBe('America/New_York')
        ->and($preference->last_digest_at)->toBeNull();

    // The saved values come back on the next render.
    $page = visit('/settings/notifications');
    $page->assertAttributeContains('[data-test="notification-opt-in"]', 'aria-checked', 'true')
        ->assertValue('[data-test="notification-threshold"]', '14')
        ->assertSeeIn('[data-test="notification-frequency"]', 'Weekly')
        ->assertSeeIn('[data-test="notification-timezone"]', 'America/New_York');

    $page->assertNoSmoke();
});

it('test_user_can_opt_out', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    app(WorkspaceContext::class)->set($workspace);
    NotificationPreference::factory()->for($owner)->enabled()->weekly()->create([
        'upcoming_threshold_days' => 21,
        'timezone' => 'Europe/Paris',
    ]);
    $this->actingAs($owner);

    $page = visit('/settings/notifications');

    $page->assertAttributeContains('[data-test="notification-opt-in"]', 'aria-checked', 'true');
    $page->click('[data-test="notification-opt-in"]');
    $page->assertAttributeContains('[data-test="notification-opt-in"]', 'aria-checked', 'false');
    $page->click('[data-test="notification-save"]');
    $page->assertSee('Notification preferences saved.');

    // Opting out only flips the flag: the other settings stay intact.
    app(WorkspaceContext::class)->set($workspace);
    $preference = NotificationPreference::query()
        ->where('user_id', $owner->id)
        ->firstOrFail();

    expect($preference->enabled)->toBeFalse()
        ->and($preference->frequency)->toBe(DigestFrequency::Weekly)
        ->and($preference->upcoming_threshold_days)->toBe(21)
        ->and($preference->timezone)->toBe('Europe/Paris');

    $page->assertNoSmoke();
});
