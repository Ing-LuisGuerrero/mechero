import { LogOut } from 'lucide-react';
import { useLayoutEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { dashboardSignIn } from '@/routes';

function conceal(hidden: boolean) {
    // Include dialogs rendered outside the React root and block keyboard input.
    document.body.inert = hidden;
    document.body.style.opacity = hidden ? '0' : '';
}

function leave() {
    conceal(true);
    window.location.replace(dashboardSignIn.url());
}

function send(session: string, method: 'GET' | 'POST' | 'DELETE') {
    const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
    return fetch('/dashboard-auth/session', {
        method,
        cache: 'no-store',
        redirect: 'error',
        keepalive: method !== 'GET',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Dashboard-Session': session,
            'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
        },
    });
}

export default function DashboardSignOut({ session }: { session: string }) {
    const [pending, setPending] = useState(false);
    const [failed, setFailed] = useState(false);

    useLayoutEffect(() => {
        let generation = 0;
        let expiry: number;
        let deadline = 0;
        let lastActivity = -Infinity;
        const channel = new BroadcastChannel('mechero-dashboard');

        async function check(activity = false) {
            const current = ++generation;
            const started = Date.now();
            try {
                const response = await send(session, activity ? 'POST' : 'GET');
                if (!response.ok) throw new Error();
                const { remaining_ms } = await response.json();
                if (current !== generation || document.hidden) return;
                if (!Number.isFinite(remaining_ms)) throw new Error();
                // Count transit time against the server budget. Another tab
                // may have extended idle time, so recheck rather than renew.
                deadline = started + remaining_ms;
                clearTimeout(expiry);
                expiry = window.setTimeout(
                    resume,
                    Math.max(0, deadline - Date.now()),
                );
                if (deadline > Date.now()) conceal(false);
            } catch {
                if (current === generation) leave();
            }
        }

        function hide() {
            generation++;
            clearTimeout(expiry);
            conceal(true);
        }
        function resume() {
            hide();
            if (!document.hidden) void check();
        }
        function activity(event: Event) {
            if (
                !event.isTrusted ||
                document.hidden ||
                document.body.inert ||
                (event.target instanceof Element &&
                    event.target.closest('[data-dashboard-sign-out]'))
            )
                return;
            const now = Date.now();
            if (now >= deadline) {
                event.preventDefault();
                event.stopImmediatePropagation();
                resume();
                return;
            }
            // Bound keyboard and wheel bursts without scheduling a heartbeat
            // that could fire after the tab goes into the background.
            if (now - lastActivity < 1000) return;
            lastActivity = now;
            void check(true);
        }
        const events = ['keydown', 'click', 'touchstart', 'wheel'];
        channel.onmessage = (event) => {
            if (event.data === 'recheck') resume();
            if (event.data === session) {
                hide();
                leave();
            }
        };
        const restore = (event: PageTransitionEvent) => {
            if (event.persisted) resume();
        };
        window.addEventListener('pagehide', hide);
        window.addEventListener('pageshow', restore);
        window.addEventListener('popstate', resume, true);
        document.addEventListener('visibilitychange', resume);
        for (const name of events)
            window.addEventListener(name, activity, true);
        resume();
        return () => {
            generation++;
            clearTimeout(expiry);
            channel.close();
            window.removeEventListener('pagehide', hide);
            window.removeEventListener('pageshow', restore);
            window.removeEventListener('popstate', resume, true);
            document.removeEventListener('visibilitychange', resume);
            for (const name of events)
                window.removeEventListener(name, activity, true);
            conceal(false);
        };
    }, [session]);

    async function signOut() {
        setPending(true);
        setFailed(false);
        try {
            await navigator.locks.request(
                'mechero-dashboard-login',
                async () => {
                    const response = await send(session, 'DELETE');
                    if (![204, 401, 409].includes(response.status))
                        throw new Error();
                    const channel = new BroadcastChannel('mechero-dashboard');
                    channel.postMessage(session);
                    channel.close();
                    leave();
                },
            );
        } catch {
            setFailed(true);
            setPending(false);
        }
    }

    return (
        <div className="ml-auto text-right" data-dashboard-sign-out>
            <Button
                type="button"
                variant="outline"
                disabled={pending}
                onClick={signOut}
            >
                <LogOut />
                {pending ? 'Signing out…' : 'Sign out of Dashboard'}
            </Button>
            {failed && (
                <p role="alert" className="text-sm text-destructive">
                    Sign-out unconfirmed. Try again.
                </p>
            )}
        </div>
    );
}
