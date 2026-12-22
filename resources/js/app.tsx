import { createInertiaApp } from '@inertiajs/react';
import type { ResolvedComponent } from '@inertiajs/react';
import { MotionConfig } from 'motion/react';
import type { ComponentType, ReactNode } from 'react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';

const appName = import.meta.env.VITE_APP_NAME || 'Luncur';
const pages = import.meta.glob<ResolvedComponent>('./pages/**/*.tsx', {
    import: 'default',
});

const loadAppLayout = () => import('@/layouts/app-layout');
const layoutLoaders = {
    welcome: [],
    auth: [() => import('@/layouts/auth-layout')],
    settings: [loadAppLayout, () => import('@/layouts/settings/layout')],
    app: [loadAppLayout],
};
type LayoutGroup = keyof typeof layoutLoaders;
const loadedLayouts = new Map<
    LayoutGroup,
    ComponentType<{ children: ReactNode }>[]
>();

function layoutGroupForPage(name: string): LayoutGroup {
    if (name === 'welcome') return 'welcome';
    if (name.startsWith('auth/')) return 'auth';
    if (name.startsWith('settings/')) return 'settings';
    return 'app';
}

async function loadLayouts(group: LayoutGroup): Promise<void> {
    if (loadedLayouts.has(group)) return;

    const modules = await Promise.all(
        layoutLoaders[group].map((load) => load()),
    );
    loadedLayouts.set(
        group,
        modules.map(({ default: layout }) => layout),
    );
}

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    async resolve(name) {
        const loadPage = pages[`./pages/${name}.tsx`];
        if (!loadPage) {
            throw new Error(`Page not found: ${name}`);
        }

        const [page] = await Promise.all([
            loadPage(),
            loadLayouts(layoutGroupForPage(name)),
        ]);
        return page;
    },
    layout: (name) => loadedLayouts.get(layoutGroupForPage(name)),
    strictMode: true,
    withApp(app) {
        return (
            <MotionConfig reducedMotion="user">
                <TooltipProvider delayDuration={0}>
                    {app}
                    <Toaster richColors />
                </TooltipProvider>
            </MotionConfig>
        );
    },
    progress: {
        color: '#155EEF',
    },
});

// This will set light / dark mode on load...
initializeTheme();
