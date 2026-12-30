import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { randomUuid } from '@/lib/uuid';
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

function openChannel(name: string) {
    return typeof window !== 'undefined' &&
        typeof window.BroadcastChannel === 'function'
        ? new BroadcastChannel(name)
        : null;
}

const accountChannel = openChannel('mechero-dashboard');
const serviceSignal = 'mechero-service';

export type AccessCheck = 'checking' | 'updating' | { retry: () => void };

// Dialogs can listen on document even when their controls are inert.
function blockWorkspaceKeys(event: KeyboardEvent) {
    if (
        event.key !== 'Escape' &&
        event.target instanceof Element &&
        event.target.closest('[data-access-check]')
    )
        return;
    event.preventDefault();
    event.stopImmediatePropagation();
}

export function concealService(hidden: boolean) {
    // Include dialogs rendered outside the React root and block keyboard input.
    for (const key of ['keydown', 'keyup'] as const) {
        if (hidden) window.addEventListener(key, blockWorkspaceKeys, true);
        else window.removeEventListener(key, blockWorkspaceKeys, true);
    }
    document.body.inert = hidden;
    document.body.style.visibility = hidden ? 'hidden' : '';
}

export function useServiceLoginLock() {
    const { localHttp } = usePage().props;
    const hasLocks =
        typeof navigator !== 'undefined' &&
        typeof navigator.locks?.request === 'function';
    const fallback =
        !hasLocks &&
        localHttp === true &&
        typeof window !== 'undefined' &&
        location.protocol === 'http:' &&
        !window.isSecureContext;

    function run<T>(operation: () => Promise<T>) {
        // Only local HTTP development can run without cross-tab serialization.
        if (fallback) return operation();
        return navigator.locks.request('mechero-service-login', operation);
    }

    return { supported: hasLocks || fallback, run };
}

export function accountLoggedOut() {
    router.flushAll();
    router.clearHistory();
    accountChannel?.postMessage('logout');
}

export function notifyServiceTabs(message: string) {
    const channel = openChannel(serviceSignal);
    if (channel) {
        channel.postMessage(message);
        channel.close();
        return;
    }

    // Ask peers to recheck with the server without storing a session identifier.
    try {
        localStorage.setItem(serviceSignal, 'recheck');
        localStorage.removeItem(serviceSignal);
    } catch {
        // With storage blocked, tabs still recheck on resume and activity.
    }
}

export function watchServiceTabs(receive: (message: string) => void) {
    const channel = openChannel(serviceSignal);
    if (channel) {
        channel.onmessage = (event) => receive(event.data);
        return () => channel.close();
    }

    function sync(event: StorageEvent) {
        if (event.key === serviceSignal && event.newValue === 'recheck')
            receive('recheck');
    }
    window.addEventListener('storage', sync);
    return () => window.removeEventListener('storage', sync);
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
    if (typeof window === 'undefined') return;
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
    // Refuse before submission if we cannot invalidate the other tabs.
    const change = `${enter ? 'terminal' : 'personal'}:${randomUuid()}`;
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
}

export function terminalRequest(
    path: string,
    data?: object,
    signal?: AbortSignal,
) {
    const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
    return fetch(`/terminal/${path}`, {
        method: data ? 'POST' : 'GET',
        signal,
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
