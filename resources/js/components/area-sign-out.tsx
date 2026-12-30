import { Form } from '@inertiajs/react';
import { LogOut } from 'lucide-react';
import { type RefObject, useLayoutEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useIsMobile } from '@/hooks/use-mobile';
import {
    type AccessCheck,
    accountLoggedOut,
    concealService,
    notifyServiceTabs,
    useAccountLogout,
    useServiceLoginLock,
    watchServiceTabs,
} from '@/lib/browser-mode';
import { logout, serviceSignIn } from '@/routes';

type Props =
    | { area: 'dashboard' }
    | {
          area: 'service';
          session: string;
          revision: string;
          refreshFloor?: (verify: boolean) => Promise<boolean>;
          setAccessCheck?: (check?: AccessCheck) => void;
          recheck?: RefObject<(() => void) | undefined>;
      };

export default function AreaSignOut(props: Props) {
    return props.area === 'service' ? (
        <ServiceSignOut {...props} />
    ) : (
        <DashboardSignOut />
    );
}

function DashboardSignOut() {
    useAccountLogout(true);
    const compact = useIsMobile();
    return (
        <Form
            {...logout.form()}
            onSuccess={accountLoggedOut}
            className="ml-auto text-right"
        >
            {({ processing }) => (
                <Button
                    type="submit"
                    variant={compact ? 'ghost' : 'outline'}
                    className={
                        compact
                            ? 'h-11 gap-1.5 text-[13px] has-[>svg]:px-2'
                            : undefined
                    }
                    disabled={processing}
                >
                    <LogOut />
                    {processing ? 'Logging out…' : 'Log out'}
                </Button>
            )}
        </Form>
    );
}

function ServiceSignOut({
    session,
    revision,
    refreshFloor,
    setAccessCheck,
    recheck,
}: Extract<Props, { area: 'service' }>) {
    const lock = useServiceLoginLock();

    function leave() {
        concealService(true);
        window.location.replace(serviceSignIn.url());
    }

    function send(method: 'GET' | 'POST' | 'DELETE') {
        const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
        return fetch('/service-auth/session', {
            method,
            cache: 'no-store',
            redirect: 'error',
            signal: AbortSignal.timeout(10000),
            keepalive: method !== 'GET',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Service-Session': session,
                'X-Service-Destinations': revision,
                'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            },
        });
    }

    const [pending, setPending] = useState(false);
    const [failed, setFailed] = useState(false);
    const action = pending ? 'Signing out…' : 'Sign out of Service';

    useLayoutEffect(() => {
        let generation = 0;
        let expiry: number;
        let deadline = 0;
        let verifiedAt = -Infinity;
        let checking = false;
        let lastActivity = -Infinity;

        async function check(activity = false) {
            const current = ++generation;
            const started = Date.now();
            const floor = refreshFloor?.(!activity);
            if (!activity)
                void floor?.then((ok) => {
                    if (!ok && current === generation) cover();
                });
            try {
                const response = await send(activity ? 'POST' : 'GET');
                if (current !== generation || document.hidden) return;
                if (response.status === 412) {
                    hide();
                    // Reopen only the current GET, never replay a form.
                    window.location.reload();
                    return;
                }
                if ([401, 403, 409, 419].includes(response.status))
                    return leave();
                if (!response.ok) throw new Error();
                const { remaining_ms } = await response.json();
                // Activity renewals never hide the floor or wait on a poll.
                // Returning to Service requires both reads from this check.
                if (!activity && floor && !(await floor)) throw new Error();
                if (current !== generation || document.hidden) return;
                if (!Number.isFinite(remaining_ms)) throw new Error();
                // Count transit time against the server budget. Another tab
                // may have extended idle time, so recheck rather than renew.
                deadline = started + remaining_ms;
                verifiedAt = started;
                clearTimeout(expiry);
                expiry = window.setTimeout(
                    resume,
                    Math.max(0, deadline - Date.now()),
                );
                if (!activity && deadline > Date.now()) {
                    checking = false;
                    if (setAccessCheck) setAccessCheck(undefined);
                    else concealService(false);
                }
            } catch {
                if (current !== generation || document.hidden) return;
                if (!setAccessCheck) return leave();
                hide();
                setAccessCheck({ retry: resume });
            }
        }

        function cover() {
            verifiedAt = -Infinity;
            concealService(true);
            setAccessCheck?.('checking');
        }
        function hide() {
            checking = true;
            generation++;
            clearTimeout(expiry);
            cover();
        }
        function resume() {
            hide();
            if (!document.hidden) void check();
        }
        function visibility() {
            const now = Date.now();
            const until = Math.min(deadline, verifiedAt + 15000);
            if (
                !setAccessCheck ||
                now < verifiedAt ||
                now >= until ||
                !document.querySelector('[data-service-floor]')
            )
                return resume();
            checking = true;
            generation++;
            clearTimeout(expiry);
            if (document.hidden) {
                concealService(true);
                setAccessCheck('checking');
                return;
            }
            // The deadline covers the screen, without cancelling the current read.
            setAccessCheck('updating');
            expiry = window.setTimeout(cover, until - now);
            void check();
        }
        function activity(event: Event) {
            if (
                !event.isTrusted ||
                checking ||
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
        const stopWatching = watchServiceTabs((message) => {
            if (message === 'recheck') resume();
            if (message === session) {
                hide();
                leave();
            }
        });
        const restore = (event: PageTransitionEvent) => {
            if (event.persisted) resume();
        };
        window.addEventListener('pagehide', hide);
        window.addEventListener('pageshow', restore);
        window.addEventListener('popstate', resume, true);
        document.addEventListener('visibilitychange', visibility);
        if (recheck) recheck.current = resume;
        for (const name of events)
            window.addEventListener(name, activity, true);
        resume();
        return () => {
            generation++;
            if (recheck) recheck.current = undefined;
            clearTimeout(expiry);
            stopWatching();
            window.removeEventListener('pagehide', hide);
            window.removeEventListener('pageshow', restore);
            window.removeEventListener('popstate', resume, true);
            document.removeEventListener('visibilitychange', visibility);
            for (const name of events)
                window.removeEventListener(name, activity, true);
            concealService(false);
        };
    }, [session, revision, refreshFloor, setAccessCheck, recheck]);

    async function signOut() {
        setPending(true);
        setFailed(false);
        async function endSession() {
            const response = await send('DELETE');
            if (![204, 401, 409].includes(response.status)) throw new Error();
            notifyServiceTabs(session);
            leave();
        }
        try {
            await lock.run(endSession);
        } catch {
            setFailed(true);
            setPending(false);
        }
    }

    return (
        <div className="ml-auto text-right" data-area-sign-out>
            <Button
                type="button"
                variant="outline"
                aria-label={action}
                title={action}
                disabled={pending}
                onClick={signOut}
            >
                <LogOut />
                <span>{action}</span>
            </Button>
            {failed && (
                <p role="alert" className="text-sm text-destructive">
                    Sign-out unconfirmed. Try again.
                </p>
            )}
        </div>
    );
}
