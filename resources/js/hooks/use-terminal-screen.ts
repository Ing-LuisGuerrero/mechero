import { useCallback, useLayoutEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import type { Seating } from '@/components/service-floor';
import type { OrderResult, OrderRequest } from '@/lib/bill-state';
import { terminalRequest } from '@/lib/browser-mode';
import { type Floor, withNewerSeating } from '@/lib/service-seating';
import { randomUuid } from '@/lib/uuid';

type Screen = {
    restaurant: string;
    branch: string;
    names: { name: string; selection: string }[];
    actor:
        | (Floor & {
              name: string;
              screen: string;
              remaining: number;
              opened?: boolean;
              updated?: boolean;
              orders?: OrderResult;
          })
        | null;
};

type Access = { status: 'verified' | 'checking' | 'failed'; screen: Screen };

function mergeSeating(screen: Screen, other?: Screen) {
    if (!screen.actor || screen.actor.screen !== other?.actor?.screen)
        return screen;
    const actor = withNewerSeating(screen.actor, other.actor);
    return actor === screen.actor ? screen : { ...screen, actor };
}

type TerminalBillRequest = {
    screen: string;
    signal: AbortSignal;
} & (
    | Seating
    | { order: Parameters<OrderRequest>[0] & { automatic_retry?: true } }
);

// A version is not a credential. Never store names, PINs or work in the browser.
const locking = 'mechero-terminal-lock';
const changed = 'mechero-terminal-change';

export function useTerminalScreen() {
    const [access, setAccess] = useState<Access>();
    const screen = access?.screen;
    const version =
        access?.status === 'verified' ? screen?.actor?.screen : undefined;
    // Track the workspace even while paused, without authorizing new writes.
    const workspace = useRef<string>(undefined);
    const [error, setError] = useState('');
    const [pending, setPending] = useState('');
    const [retry, setRetry] = useState('');
    const [selected, setSelected] = useState('');
    const generation = useRef(0);
    const invalidated = useRef(0);
    const deadline = useRef(0);
    const expiry = useRef<number>(undefined);
    const writing = useRef(false);
    const opening = useRef<{
        generation: number;
        signal: AbortSignal;
        cancelling?: number;
    }>(undefined);

    // A temporary pause keeps only an existing actor's keyed workspace.
    // Lock, revocation and a new screen discard it, as well as any PIN.
    const hide = useCallback((pause?: 'checking' | 'failed') => {
        invalidated.current = ++generation.current;
        window.clearTimeout(expiry.current);
        deadline.current = 0;
        if (!pause) workspace.current = undefined;
        setAccess((current) =>
            pause && current?.screen.actor
                ? { status: pause, screen: current.screen }
                : undefined,
        );
        setError('');
        setRetry('');
        setSelected('');
    }, []);

    const check = useCallback(
        async function check(
            activity?: string | TerminalBillRequest,
            message = '',
        ) {
            if (document.hidden || writing.current) return;
            const billRequest = typeof activity === 'object';
            const order =
                billRequest && 'order' in activity ? activity.order : undefined;
            // A poll can release the table before the cancellation receipt arrives.
            // Keep the old visit locked without blocking work on another bill.
            const active = opening.current;
            if (
                active?.generation === generation.current &&
                !active.signal.aborted
            ) {
                if (!billRequest || !active.cancelling)
                    return 'not-sent' as const;
                const bill = 'visit' in activity ? activity.visit : order?.bill;
                if (bill === active.cancelling) return 'not-sent' as const;
            }
            const current = ++generation.current;
            const started = Date.now();
            let result: Response | undefined;
            try {
                if (billRequest) {
                    opening.current = {
                        generation: current,
                        signal: activity.signal,
                        cancelling:
                            order?.action === 'cancel' ? order.bill : undefined,
                    };
                    const { signal, ...party } = activity;
                    result =
                        'order' in party
                            ? await terminalRequest(
                                  'orders',
                                  { screen: party.screen, ...party.order },
                                  signal,
                              )
                            : await terminalRequest('bills', party, signal);
                } else {
                    result = await (activity
                        ? terminalRequest('activity', { screen: activity })
                        : terminalRequest(
                              'screen',
                              undefined,
                              AbortSignal.timeout(10000),
                          ));
                }
                if (!result.ok) throw result;
                const next: Screen = await result.json();
                // A return invalidates reads, not the receipt of a write already
                // sent. Reconcile only newer seating for the same actor. Never
                // renew the access deadline from a superseded response.
                if (
                    billRequest &&
                    order?.action !== 'view' &&
                    (document.hidden || current !== generation.current)
                ) {
                    // Expiry returns a locked screen, not a receipt.
                    if (
                        next.actor === null &&
                        workspace.current === activity.screen
                    ) {
                        hide();
                        void check();
                    }
                    if (next.actor?.screen !== activity.screen) return;
                    setAccess((active) =>
                        active &&
                        active.screen.actor?.screen === activity.screen
                            ? {
                                  ...active,
                                  screen: mergeSeating(active.screen, next),
                              }
                            : active,
                    );
                    return (
                        next.actor.orders ??
                        next.actor.updated ??
                        next.actor.opened
                    );
                }
                if (document.hidden) return;
                if (current !== generation.current) {
                    if (
                        current <= invalidated.current ||
                        Date.now() >= deadline.current
                    )
                        return;
                    // An earlier poll can see a later bill without renewing access.
                    if (!billRequest)
                        setAccess((active) =>
                            active?.status === 'verified'
                                ? {
                                      ...active,
                                      screen: mergeSeating(active.screen, next),
                                  }
                                : active,
                        );
                    return;
                }
                window.clearTimeout(expiry.current);
                setRetry('');
                setError(message);
                if (next.actor) {
                    if (localStorage.getItem(locking) === next.actor.screen) {
                        hide();
                        setRetry(next.actor.screen);
                        return;
                    }
                    // Count transit time against the server budget. Never extend it locally.
                    deadline.current = started + next.actor.remaining;
                    const delay = deadline.current - Date.now();
                    if (!Number.isFinite(delay)) throw new Error();
                    if (delay <= 0) {
                        hide('checking');
                        void check();
                        return;
                    }
                    expiry.current = window.setTimeout(() => {
                        hide('checking');
                        void check();
                    }, delay);
                }
                workspace.current = next.actor?.screen;
                setAccess((active) => ({
                    status: 'verified',
                    screen: mergeSeating(next, active?.screen),
                }));
                return (
                    next.actor?.orders ??
                    next.actor?.updated ??
                    next.actor?.opened
                );
            } catch (error) {
                if (billRequest) {
                    const denied =
                        result && [401, 403, 409, 419].includes(result.status);
                    // A denial also invalidates an in-flight check of this screen.
                    if (
                        denied &&
                        order?.action !== 'view' &&
                        workspace.current === activity.screen
                    ) {
                        hide('checking');
                        void check();
                    } else if (
                        current === generation.current &&
                        !activity.signal.aborted
                    ) {
                        // The screen and orders share a budget. Keep the original deadline
                        // and wait before offering a manual retry instead of polling now.
                        if ('order' in activity && result?.status === 429) {
                            const seconds = Number(
                                result.headers.get('Retry-After') ?? 1,
                            );
                            await new Promise((resolve) =>
                                window.setTimeout(resolve, seconds * 1000),
                            );
                            throw error;
                        }
                        opening.current = undefined;
                        if (denied) hide('checking');
                        void check();
                    }
                    throw error;
                }
                if (current !== generation.current) return;
                // A capacity denial on the identity recheck cannot renew or replace the actor.
                if (result?.status === 429 && Date.now() < deadline.current)
                    return;
                hide(
                    result && [401, 403, 409, 419].includes(result.status)
                        ? undefined
                        : 'failed',
                );
                setError('Service is unavailable on this terminal.');
            } finally {
                if (opening.current?.generation === current)
                    opening.current = undefined;
            }
        },
        [hide],
    );

    const pause = useCallback(() => flushSync(() => hide('checking')), [hide]);
    const resume = useCallback(() => {
        pause();
        void check();
    }, [pause, check]);
    useLayoutEffect(() => {
        function offline() {
            hide('failed');
            setError('Service is unavailable on this terminal.');
        }
        function sync(event: StorageEvent) {
            if (event.key === changed || event.key === locking) resume();
        }
        function restore(event: PageTransitionEvent) {
            if (event.persisted) resume();
        }
        let last = Date.now();
        const interval = window.setInterval(() => {
            if (document.body.inert) return;
            const now = Date.now();
            if (now - last > 20000 || now < last) resume();
            else void check();
            last = now;
        }, 15000);
        window.addEventListener('storage', sync);
        window.addEventListener('pagehide', pause);
        window.addEventListener('pageshow', restore);
        window.addEventListener('popstate', resume);
        window.addEventListener('offline', offline);
        window.addEventListener('online', resume);
        document.addEventListener('freeze', pause);
        document.addEventListener('resume', resume);
        document.addEventListener('visibilitychange', resume);
        void check();
        return () => {
            generation.current++;
            workspace.current = undefined;
            window.clearTimeout(expiry.current);
            window.clearInterval(interval);
            window.removeEventListener('storage', sync);
            window.removeEventListener('pagehide', pause);
            window.removeEventListener('pageshow', restore);
            window.removeEventListener('popstate', resume);
            window.removeEventListener('offline', offline);
            window.removeEventListener('online', resume);
            document.removeEventListener('freeze', pause);
            document.removeEventListener('resume', resume);
            document.removeEventListener('visibilitychange', resume);
        };
    }, [check, hide, pause, resume]);

    useLayoutEffect(() => {
        if (!version) return;
        let last = -Infinity;
        function input(event: Event) {
            if (!event.isTrusted || document.hidden || writing.current) return;
            const now = Date.now();
            if (now >= deadline.current) {
                event.preventDefault();
                event.stopImmediatePropagation();
                resume();
                return;
            }
            if (
                event.target instanceof Element &&
                event.target.closest('button')
            )
                return;
            if (now - last < 1000) return;
            last = now;
            void check(version);
        }
        const events = ['click', 'keydown', 'touchstart', 'wheel'];
        for (const event of events) window.addEventListener(event, input, true);
        return () => {
            for (const event of events)
                window.removeEventListener(event, input, true);
        };
    }, [version, check, resume]);

    async function change(
        action: 'unlock' | 'lock' | 'switch',
        data: { screen: string } | { selection: string; service_pin: string },
    ) {
        if (writing.current || document.hidden) return;
        writing.current = true;
        hide();
        setPending(action);
        let message = '';
        try {
            // A lost lock response must not reveal the old actor, even on reload.
            if ('screen' in data) localStorage.setItem(locking, data.screen);
            const response = await terminalRequest(
                action === 'unlock' ? 'unlock' : 'lock',
                data,
            );
            if (response.status === 422 && action === 'unlock') {
                message =
                    'Could not unlock Service. Select your name and try again.';
            } else if (response.status === 429 && action === 'unlock') {
                message =
                    'Service is busy. No PIN attempt was counted. Try again shortly.';
            } else if (!response.ok) throw new Error();
        } catch {
            message =
                'Could not confirm the change. Check terminal access again.';
        } finally {
            writing.current = false;
            setPending('');
            try {
                localStorage.setItem(changed, randomUuid());
                void check(undefined, message);
            } catch {
                setError(
                    'Browser storage is unavailable. Keep this terminal attended.',
                );
            }
        }
    }

    async function saveSeating(party: Seating, signal: AbortSignal) {
        if (!version || writing.current || document.hidden)
            return 'not-sent' as const;
        const result = await check({ screen: version, ...party, signal });
        if (result === 'not-sent') return result;
        if (typeof result !== 'boolean') return 'unconfirmed' as const;
        return result ? ('confirmed' as const) : ('rejected' as const);
    }

    const orderRequest: OrderRequest = async (
        order,
        signal,
        automaticRetry,
    ) => {
        if (!version) throw new Error();
        const result = await check({
            screen: version,
            order: automaticRetry ? { ...order, automatic_retry: true } : order,
            signal,
        });
        if (typeof result !== 'object') throw new Error();
        return result;
    };

    const employee = screen?.names.find(
        (person) => person.selection === selected,
    );
    return {
        screen,
        employee,
        setSelected,
        pending,
        error,
        retry,
        change,
        saveSeating,
        orderRequest,
        accessCheck:
            access?.status === 'failed'
                ? { retry: resume }
                : access?.status === 'checking'
                  ? access.status
                  : undefined,
    };
}
