<?php

use App\Actions\Projects\CreateProject;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * The shared flash banner is the app's single confirmation channel: it has
 * to leave the DOM a few seconds after it appears, and a flash landing on
 * the same page after a dismissal has to arm a fresh banner.
 */

/**
 * Archives a project from the /projects list through the row menu and the
 * confirmation dialog, landing back on the list with the confirmation flash.
 */
function archiveProjectFromList(PendingAwaitablePage $page, string $name): void
{
    $page->click("button[aria-label=\"Actions for {$name}\"]")
        ->click('Archive…')
        ->click('Archive');
}

it('leaves the dom five seconds after the flash appears', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    CreateProject::run($workspace, $owner, ['name' => 'Flash target']);
    $this->actingAs($owner);

    $page = visit('/projects');

    archiveProjectFromList($page, 'Flash target');

    $page->assertSeeIn('@flash-banner', 'Project "Flash target" archived.');

    // The delay under test is client-side: past it the banner has left the
    // DOM (wait spans the 5s auto-dismiss plus its fade-out).
    $page->wait(6);
    $page->assertNotPresent('[data-test="flash-banner"]');

    $page->assertNoSmoke();
});

it('arms a fresh banner when a new flash lands after a dismissal', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    CreateProject::run($workspace, $owner, ['name' => 'First flash']);
    CreateProject::run($workspace, $owner, ['name' => 'Second flash']);
    $this->actingAs($owner);

    $page = visit('/projects');

    archiveProjectFromList($page, 'First flash');
    $page->assertSeeIn('@flash-banner', 'Project "First flash" archived.');

    // The first confirmation leaves the DOM…
    $page->wait(6);
    $page->assertNotPresent('[data-test="flash-banner"]');

    // …and the next flash on the same page arms a fresh banner.
    archiveProjectFromList($page, 'Second flash');
    $page->assertSeeIn('@flash-banner', 'Project "Second flash" archived.');

    $page->assertNoSmoke();
});
