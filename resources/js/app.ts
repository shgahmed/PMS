import '../css/app.css';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import ButtonHoldSummary from './components/ButtonHoldSummary.vue';
import { initializeTheme } from './composables/useAppearance';
import { i18n, setI18nLocale } from './i18n';

const appBrand = 'PMS - Elegant Properties';

createInertiaApp({
    title: (title) => (title ? `${appBrand} · ${title}` : appBrand),
    resolve: (name) => resolvePageComponent(`./pages/${name}.vue`, import.meta.glob<DefineComponent>('./pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        setI18nLocale((props.initialPage.props.locale as string) || 'bn');

        createApp({
            render: () => h('div', { class: 'contents' }, [h(App, props), h(ButtonHoldSummary)]),
        })
            .use(plugin)
            .use(ZiggyVue)
            .use(i18n)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// Installable app: the service worker keeps only the app's own files and an offline page (never data). Needs https (or localhost).
if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
