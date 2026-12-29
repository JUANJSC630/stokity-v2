import '../css/app.css';
import '../css/print.css';
import '../css/rdr-dark-overrides.css';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { initializeTheme } from './hooks/use-appearance';
import { pageTitle } from './lib/app-name';

createInertiaApp({
    title: (title) => pageTitle(title),
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob(['./pages/**/*.tsx', '!./pages/**/__tests__/**'])),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
    },
    progress: {
        color: '#3F3F46',
        showSpinner: true,
    },
});

initializeTheme();
