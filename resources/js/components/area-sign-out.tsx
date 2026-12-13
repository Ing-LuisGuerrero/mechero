import { router } from '@inertiajs/react';
import { LogOut } from 'lucide-react';
import { useLayoutEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useIsMobile } from '@/hooks/use-mobile';
import { dashboardSignIn, serviceSignIn } from '@/routes';

function conceal(hidden: boolean) {
    // Include dialogs rendered outside the React root and block keyboard input.
    document.body.inert = hidden;
    document.body.style.opacity = hidden ? '0' : '';
}

type Props = { session: string; revision: string } & (
    | { area: 'dashboard'; restaurant?: number }
    | { area: 'service'; restaurant?: never }
);

export default function AreaSignOut({
    session,
    area,
    revision,
    restaurant,
}: Props) {
    const label = area === 'service' ? 'Service' : 'Dashboard';
    function leave() {
        conceal(true);
        window.location.replace(
            area === 'service' ? serviceSignIn.url() : dashboardSignIn.url(),
        );
    }

    function send(method: 'GET' | 'POST' | 'DELETE') {
        const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
        return fetch(`/${area}-auth/session`, {
            method,
            cache: 'no-store',
            redirect: 'error',
            keepalive: method !== 'GET',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                [`X-${label}-Session`]: session,
                [area === 'service'
                    ? 'X-Service-Destinations'
                    : 'X-Dashboard-Revision']: revision,
                ...(restaurant
                    ? { 'X-Dashboard-Restaurant': String(restaurant) }
                    : {}),
                'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            },
        });
    }

    const [pending, setPending] = useState(false);
    const [failed, setFailed] = useState(false);
    const compact = useIsMobile() && area === 'dashboard';
    const action = pending ? 'Signing out…' : `Sign out of ${label}`;

    useLayoutEffect(() => {
        let generation = 0;
        let expiry: number;
        let deadline = 0;
        let lastActivity = -Infinity;
        let saving = false;
        let recheckAfterSave = false;
        const channel = new BroadcastChannel(`mechero-${area}`);

        async function check(activity = false) {
            const current = ++generation;
            const started = Date.now();
            try {
                const response = await send(activity ? 'POST' : 'GET');
                if (current !== generation || document.hidden) return;
                if (response.status === 412) {
                    hide();
                    // The save itself may have changed the revision. Keep the old
                    // page hidden without discarding the incoming confirmation.
                    if (saving) {
                        recheckAfterSave = true;
                        return;
                    }
                    // Reopen only the current GET, never replay a form.
                    window.location.reload();
                    return;
                }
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
                    event.target.closest('[data-area-sign-out]'))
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
        const stopStart = router.on('start', ({ detail: { visit } }) => {
            if (!visit.async)
                saving = area === 'dashboard' && visit.method !== 'get';
        });
        const stopFinish = router.on('finish', ({ detail: { visit } }) => {
            if (visit.async || !saving) return;
            saving = false;
            if (recheckAfterSave) {
                recheckAfterSave = false;
                resume();
            }
        });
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
            stopStart();
            stopFinish();
            window.removeEventListener('pagehide', hide);
            window.removeEventListener('pageshow', restore);
            window.removeEventListener('popstate', resume, true);
            document.removeEventListener('visibilitychange', resume);
            for (const name of events)
                window.removeEventListener(name, activity, true);
            conceal(false);
        };
    }, [session, area, revision, restaurant]);

    async function signOut() {
        setPending(true);
        setFailed(false);
        try {
            await navigator.locks.request(`mechero-${area}-login`, async () => {
                const response = await send('DELETE');
                if (![204, 401, 409].includes(response.status))
                    throw new Error();
                const channel = new BroadcastChannel(`mechero-${area}`);
                channel.postMessage(session);
                channel.close();
                leave();
            });
        } catch {
            setFailed(true);
            setPending(false);
        }
    }

    return (
        <div className="ml-auto text-right" data-area-sign-out>
            <Button
                type="button"
                variant={compact ? 'ghost' : 'outline'}
                className={
                    compact
                        ? 'h-11 gap-1.5 text-[13px] has-[>svg]:px-2'
                        : undefined
                }
                aria-label={action}
                disabled={pending}
                onClick={signOut}
            >
                <LogOut />
                {compact && !pending ? 'Sign out' : action}
            </Button>
            {failed && (
                <p role="alert" className="text-sm text-destructive">
                    Sign-out unconfirmed. Try again.
                </p>
            )}
        </div>
    );
}
