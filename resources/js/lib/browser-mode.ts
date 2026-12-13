import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { login } from '@/routes';

// A change signal only. The encrypted HttpOnly cookie selects the server context.
const signal = 'mechero-browser-mode';

function replacePage(path: string) {
    // Forced sign-out must bypass unsaved-edit prompts before hiding the page.
    document.body.inert = true;
    document.documentElement.style.visibility = 'hidden';
    router.clearHistory();
    window.location.replace(path);
}

const accountChannel =
    typeof window !== 'undefined' && 'BroadcastChannel' in window
        ? new BroadcastChannel('mechero-dashboard')
        : null;

export function accountLoggedOut() {
    router.flushAll();
    router.clearHistory();
    accountChannel?.postMessage('logout');
}

export function useAccountLogout(dashboard = false) {
    useEffect(() => {
        function receive(event: MessageEvent) {
            if (event.data === 'logout')
                replacePage(
                    dashboard
                        ? login.url({ query: { dashboard: 1 } })
                        : login.url(),
                );
        }
        accountChannel?.addEventListener('message', receive);
        return () => accountChannel?.removeEventListener('message', receive);
    }, [dashboard]);
}

export function watchBrowserMode() {
    if (typeof window === 'undefined' || !window.isSecureContext) return;
    let initial: string | null;
    try {
        initial = localStorage.getItem(signal);
    } catch {
        // Switching requires working cross-tab storage. Personal pages still load.
        return;
    }
    function check() {
        const next = localStorage.getItem(signal);
        if (next !== initial)
            replacePage(next?.startsWith('terminal:') ? '/terminal' : '/');
    }
    window.addEventListener('storage', check);
    document.addEventListener('visibilitychange', check);
    window.addEventListener('pagehide', (event) => {
        if (event.persisted)
            document.documentElement.style.visibility = 'hidden';
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) window.location.reload();
    });
}

export async function switchBrowserMode(enter: boolean) {
    // Wait for any outstanding Service login response before switching modes.
    await navigator.locks.request('mechero-service-login', async () => {
        // Refuse before submission if we cannot invalidate the other tabs.
        const change = `${enter ? 'terminal' : 'personal'}:${crypto.randomUUID()}`;
        localStorage.setItem(`${signal}-check`, change);
        try {
            const response = await terminalRequest(enter ? 'enter' : 'leave', {
                confirmed: true,
            });
            if (!response.ok) throw new Error();
        } finally {
            // A lost response may already have ended the personal sessions.
            localStorage.setItem(signal, change);
            router.clearHistory();
        }
        replacePage(enter ? '/terminal' : '/');
    });
}

export function terminalRequest(path: string, data?: object) {
    const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
    return fetch(`/terminal/${path}`, {
        method: data ? 'POST' : 'GET',
        cache: 'no-store',
        redirect: 'error',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
        },
        body: data ? JSON.stringify(data) : undefined,
    });
}
