import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '../css/app.css';
import { ToastProvider } from '@/components/ui/toast-provider';
import { initializeTheme } from '@/hooks/use-appearance';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    id: 'app',
    title: (title) =>
        title
            ? title.endsWith(`| ${appName}`)
                ? title
                : `${title} - ${appName}`
            : appName,
    resolve: (name) =>
        resolvePageComponent(
            `./pages/${name}.tsx`,
            import.meta.glob([
                './pages/**/*.tsx',
                '!./pages/**/__tests__/**',
                '!./pages/**/*.test.tsx',
                '!./pages/**/*.spec.tsx',
            ]),
        ),
    setup({ el, App, props }) {
        if (!(el instanceof HTMLElement)) {
            console.error(
                'Unable to mount React app: #app root element was not found.',
            );

            return;
        }

        const root = createRoot(el);

        root.render(
            <StrictMode>
                <ToastProvider initialPage={props.initialPage}>
                    <App {...props} />
                </ToastProvider>
            </StrictMode>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
