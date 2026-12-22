import { Check, ChefHat, SlidersHorizontal } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import TicketGrid, {
    type SheetPositions,
    type Ticket,
    type TicketLayout,
} from '@/components/ticket-grid';
import { Button } from '@/components/ui/button';

export type StationAccess = {
    stations: Record<string, string>;
    employeeId: number;
    branchId: number;
};

type Identity = { session?: string; screen?: string };

function initialSelection(
    allowed: string[],
    preference: string,
    branch: number,
) {
    if (allowed.length === 1) return allowed;
    if (typeof window !== 'undefined') {
        for (const key of [`mechero-stations:${branch}:device`, preference]) {
            const saved = localStorage.getItem(key)?.split(',');
            if (saved?.every((id) => allowed.includes(id)))
                return [...new Set(saved)];
        }
    }
    return [];
}

export default function Preparation({
    access,
    session,
    screen,
}: Identity & { access: StationAccess }) {
    const { stations, employeeId, branchId } = access;
    const preference = `mechero-stations:${branchId}:${employeeId}`;
    const allowed = Object.keys(stations);
    const [selected, select] = useState(() =>
        initialSelection(allowed, preference, branchId),
    );
    const [draft, edit] = useState<string[] | null>(
        selected.length ? null : [],
    );
    return (
        <section
            data-preparation
            aria-label="Preparation"
            className="flex min-h-0 flex-1 flex-col wrap-anywhere"
        >
            {draft ? (
                <div className="overflow-y-auto p-4 sm:p-8">
                    <div className="mx-auto max-w-md space-y-4 rounded-2xl border bg-card p-5 shadow-xs">
                        <h2 className="text-xl font-semibold">
                            Choose stations
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Select one or more stations to view their tickets
                            together.
                        </p>
                        <div className="grid gap-2">
                            {allowed.map((id) => (
                                <Button
                                    key={id}
                                    variant="outline"
                                    aria-pressed={draft.includes(id)}
                                    className="h-auto min-h-13 justify-between rounded-xl text-left text-base whitespace-normal aria-pressed:border-orange-500 aria-pressed:bg-orange-500/10"
                                    onClick={() =>
                                        edit(
                                            draft.includes(id)
                                                ? draft.filter(
                                                      (value) => value !== id,
                                                  )
                                                : [...draft, id],
                                        )
                                    }
                                >
                                    {stations[id]}
                                    {draft.includes(id) && <Check />}
                                </Button>
                            ))}
                        </div>
                        <div className="flex justify-end gap-2">
                            {!!selected.length && (
                                <Button
                                    variant="ghost"
                                    className="h-12"
                                    onClick={() => edit(null)}
                                >
                                    Cancel
                                </Button>
                            )}
                            <Button
                                className="h-12 rounded-xl"
                                disabled={!draft.length}
                                onClick={() => {
                                    localStorage.setItem(
                                        preference,
                                        draft.join(','),
                                    );
                                    select(draft);
                                    edit(null);
                                }}
                            >
                                View tickets
                            </Button>
                        </div>
                    </div>
                </div>
            ) : (
                <div className="flex items-center justify-between gap-3 px-3 pt-3 sm:px-6 sm:pt-5">
                    <h2 className="max-h-[20dvh] overflow-auto text-xl font-semibold tracking-tight">
                        {selected.map((id) => stations[id]).join(' · ')}
                    </h2>
                    {allowed.length > 1 && (
                        <Button
                            variant="outline"
                            className="min-h-11 rounded-xl"
                            onClick={() => edit(selected)}
                        >
                            <SlidersHorizontal />
                            Stations
                        </Button>
                    )}
                </div>
            )}
            {selected.length > 0 && (
                <LiveTickets
                    key={JSON.stringify([selected, session, screen])}
                    paused={draft !== null}
                    selected={selected}
                    session={session}
                    screen={screen}
                />
            )}
        </section>
    );
}

function LiveTickets({
    selected,
    paused,
    session,
    screen,
}: Identity & { selected: string[]; paused: boolean }) {
    // Keep only reading position and geometry while choosing stations or retrying.
    const [layout, setLayout] = useState<TicketLayout>({
        columns: 0,
        stacks: {},
    });
    const scroll = useRef(0);
    const positions: SheetPositions = useRef(new Map());
    const [anchors, setAnchors] = useState<Record<string, number>>({});
    const [snapshot, setSnapshot] = useState<{
        tickets: Ticket[];
        received: number;
    } | null>();
    useLayoutEffect(() => {
        if (paused) {
            setSnapshot(undefined);
            return;
        }
        const query = new URLSearchParams();
        for (const id of selected) query.append('stations[]', id);
        if (screen) query.set('screen', screen);
        const path = screen ? '/terminal' : window.location.pathname;
        let timer: number;
        let active: AbortController;
        async function poll() {
            const controller = new AbortController();
            active = controller;
            try {
                const response = await fetch(`${path}/tickets?${query}`, {
                    headers: {
                        Accept: 'application/json',
                        ...(session ? { 'X-Service-Session': session } : {}),
                    },
                    cache: 'no-store',
                    redirect: 'error',
                    signal: AbortSignal.any([
                        controller.signal,
                        AbortSignal.timeout(7000),
                    ]),
                });
                if (controller.signal.aborted) return;
                if ([401, 403, 404, 409].includes(response.status)) {
                    setSnapshot(null);
                    window.location.reload();
                    return;
                }
                if (!response.ok) throw response;
                const tickets: Ticket[] = await response.json();
                if (!controller.signal.aborted) {
                    if (positions.current.size) {
                        const activeIds = new Set(
                            tickets.map((ticket) => ticket.id),
                        );
                        for (const id of positions.current.keys()) {
                            if (!activeIds.has(id))
                                positions.current.delete(id);
                        }
                    }
                    if (!tickets.length) {
                        scroll.current = 0;
                        setAnchors({});
                        setLayout({ columns: 0, stacks: {} });
                    }
                    setSnapshot({ tickets, received: performance.now() });
                }
            } catch {
                if (!controller.signal.aborted) setSnapshot(null);
            }
            if (!controller.signal.aborted)
                timer = window.setTimeout(poll, 2000);
        }
        function stop() {
            active?.abort();
            window.clearTimeout(timer);
        }
        function refresh() {
            stop();
            setSnapshot(undefined);
            if (!document.hidden) void poll();
        }
        refresh();
        document.addEventListener('visibilitychange', refresh);
        return () => {
            stop();
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [selected, session, screen, paused]);
    if (paused) return null;
    if (snapshot?.tickets.length)
        return (
            <TicketGrid
                {...snapshot}
                layout={layout}
                setLayout={setLayout}
                scroll={scroll}
                positions={positions}
                anchors={anchors}
                onSheet={(id, start) =>
                    setAnchors((previous) => ({ ...previous, [id]: start }))
                }
            />
        );
    return (
        <div
            role="status"
            className="grid flex-1 place-content-center justify-items-center gap-3 p-5 text-center"
        >
            <ChefHat className="size-10 text-muted-foreground" />
            <p className="text-lg font-semibold">
                {snapshot === undefined
                    ? 'Loading tickets…'
                    : snapshot === null
                      ? 'Unable to refresh tickets. Retrying…'
                      : 'No tickets waiting'}
            </p>
            {snapshot && (
                <p className="text-sm text-muted-foreground">
                    New tickets will appear here automatically.
                </p>
            )}
        </div>
    );
}
