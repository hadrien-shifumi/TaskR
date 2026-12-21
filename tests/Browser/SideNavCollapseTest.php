<?php

use App\Support\WorkspaceContext;

it('collapses the sidebar to an icon rail from its toggle and expands it back', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit('/');

    $page->assertPresent('[data-test="sidebar-collapse-toggle"]');

    // The fold must animate, not snap: the layout grid transitions its
    // column track instead of swapping it outright.
    $transition = $page->script(<<<'JS'
        getComputedStyle(document.querySelector('div#app > div.grid')).transitionProperty
        JS);
    expect($transition)->toContain('grid-template-columns');

    // Expanded by default: full-width rail, brand name visible.
    $expanded = $page->script(<<<'JS'
        (() => {
            const aside = document.querySelector('aside');
            return {
                width: aside.getBoundingClientRect().width,
                brandGone: !aside.textContent.includes('Taskr'),
            };
        })()
        JS);
    expect($expanded['width'])->toBeGreaterThanOrEqual(200)
        ->and($expanded['brandGone'])->toBeFalse();

    // Click the toggle and wait for the rail to settle: the width animates,
    // so the probe polls until two consecutive readings match (a fixed sleep
    // would either flake or mask a missing transition).
    $toggleAndSettle = <<<'JS'
        new Promise((resolve) => {
            const aside = document.querySelector('aside');
            const button = document.querySelector('[data-test="sidebar-collapse-toggle"]');
            button.click();
            const start = Date.now();
            let last = -1;
            const check = () => {
                const width = aside.getBoundingClientRect().width;
                const settled = Math.abs(width - last) < 0.5;
                if ((settled && Date.now() - start > 350) || Date.now() - start > 5000) {
                    resolve({
                        width: width,
                        brandGone: !aside.textContent.includes('Taskr'),
                    });
                    return;
                }
                last = width;
                setTimeout(check, 50);
            };
            setTimeout(check, 50);
        })
        JS;

    $collapsed = $page->script($toggleAndSettle);
    expect($collapsed['width'])->toBeLessThan(100, 'the collapsed rail must stay icon-width')
        ->and($collapsed['brandGone'])->toBeTrue('the brand name must hide when collapsed');

    // The rail stays usable and accessible while collapsed.
    $page->assertPresent('aside [aria-label="Switch workspace"]')
        ->assertPresent('aside [aria-label="Account menu"]')
        ->assertNoAccessibilityIssues();

    $restored = $page->script($toggleAndSettle);
    expect($restored['width'])->toBeGreaterThanOrEqual(200)
        ->and($restored['brandGone'])->toBeFalse();

    $page->assertNoSmoke();
});

it('keeps the collapsed state and the active entry across in-app navigations', function () {
    [$owner, $workspace] = setupBrowserWorkspace();
    app(WorkspaceContext::class)->set($workspace);
    $this->actingAs($owner);

    $page = visit('/');
    $page->assertPresent('[data-test="sidebar-collapse-toggle"]');

    // Fold first and let the rail settle before navigating, so the nav click
    // lands on a stable layout.
    $page->script(<<<'JS'
        new Promise((resolve) => {
            const aside = document.querySelector('aside');
            const button = document.querySelector('[data-test="sidebar-collapse-toggle"]');
            button.click();
            const start = Date.now();
            let last = -1;
            const check = () => {
                const width = aside.getBoundingClientRect().width;
                const settled = Math.abs(width - last) < 0.5;
                if ((settled && Date.now() - start > 350) || Date.now() - start > 5000) {
                    resolve(width);
                    return;
                }
                last = width;
                setTimeout(check, 50);
            };
            setTimeout(check, 50);
        })
        JS);

    // In-app navigation: the layout remounts on the next page, the persisted
    // preference must keep the rail collapsed.
    $page->click('nav[aria-label="Main"] a[href$="/issues"]');
    $page->waitForEvent('networkidle');
    $page->assertPathIs('/issues');

    $result = $page->script(<<<'JS'
        (() => {
            const aside = document.querySelector('aside');
            const active = aside.querySelector('nav a[aria-current="page"]');
            return {
                width: aside.getBoundingClientRect().width,
                activeHref: active ? active.getAttribute('href') : null,
                activeLabel: active ? active.textContent.trim() : null,
            };
        })()
        JS);

    // The collapsed state survives the navigation, and the active entry
    // keeps its marker and its accessible name (the label is still there,
    // just visually hidden on the icon rail).
    expect($result['width'])->toBeLessThan(100, 'the collapsed state must survive the navigation')
        ->and($result['activeHref'])->toEndWith('/issues')
        ->and($result['activeLabel'])->toBe('Issues');

    $page->assertNoSmoke();
});
