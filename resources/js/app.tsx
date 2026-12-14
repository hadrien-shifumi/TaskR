import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import type { ComponentType } from 'react';
import i18n, { initI18n } from './i18n';
import { trackInAppNavigation } from './lib/back-navigation';

const pages = import.meta.glob<{ default: ComponentType }>(['./Pages/**/*.tsx', '!./Pages/**/components/**/*.tsx']);

// PWA: register the shell service worker once the page is loaded (production
// builds only — the dev server serves unbundled assets that must not be cached).
if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        void navigator.serviceWorker.register('/sw.js', { scope: '/' });
    });
}

createInertiaApp({
    title: (title) => `${title} - Taskr`,
    resolve: async (name) => {
        const page = pages[`./Pages/${name}.tsx`];

        if (!page) {
            throw new Error(`Page not found: ${name}`);
        }

        const module = await page();

        return module.default;
    },
    setup({ el, App, props }) {
        initI18n(
            typeof props.initialPage.props.locale === 'string'
                ? props.initialPage.props.locale
                : 'en',
        );

        // Keep the client language in sync with the server-resolved locale
        // (users.locale) on every Inertia response.
        router.on('success', (event) => {
            const locale = (event.detail.page.props as Record<string, unknown>).locale;

            if (typeof locale === 'string' && locale !== i18n.language) {
                void i18n.changeLanguage(locale);
            }
        });

        // Pagebar back buttons: count the in-app page visits so they can
        // return through the browser history instead of a hardcoded route.
        trackInAppNavigation();

        createRoot(el).render(<App {...props} />);
    },
});
