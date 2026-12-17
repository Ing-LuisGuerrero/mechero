import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthEntryLayout from '@/layouts/auth/auth-entry-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { watchBrowserMode } from '@/lib/browser-mode';

const appName = import.meta.env.VITE_APP_NAME || 'Mechero';

watchBrowserMode();

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'welcome':
            case name === 'auth/service-branch':
            case name === 'auth/terminal-service':
                return null;
            case name.startsWith('auth/'):
                return AuthEntryLayout;
            case name.startsWith('settings/'):
            case name.startsWith('teams/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: 'var(--muted-foreground)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
