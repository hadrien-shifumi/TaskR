import { router } from '@inertiajs/react';

/**
 * Counts the page visits pushed inside the app since the last full page
 * load, so the pagebar back buttons can offer a real "back": browser
 * history back when the user navigated within the app, the canonical
 * parent route on a fresh visit (deep link, reload) where there is no
 * in-app history to return to.
 *
 * `visit` navigations push a history entry ahead of the current page;
 * `history` navigations (browser back/forward) walk that count down so a
 * page reached through history never claims an entry that is no longer
 * ahead of it. `initial` — the full load itself — leaves the count at
 * zero, which is exactly the deep-link case the fallback covers.
 */
let visitsAhead = 0;

/** Wire the counter to the Inertia router; call once at app boot. */
export function trackInAppNavigation(): void {
    router.on('navigate', (event) => {
        if (event.detail.type === 'visit') {
            visitsAhead += 1;
        } else if (event.detail.type === 'history') {
            visitsAhead = Math.max(0, visitsAhead - 1);
        }
    });
}

/** Whether the current page was reached by an in-app navigation. */
export function canGoBackInApp(): boolean {
    return visitsAhead > 0;
}