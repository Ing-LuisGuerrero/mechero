import { DoorOpen, UsersRound } from 'lucide-react';
import { useLayoutEffect, useState } from 'react';
import { DialogDescription, DialogTitle } from '@/components/ui/dialog';

type Entry = { time: string; employee: string };
type History = {
    table: string;
    timeZone: string | null;
    opening: Entry & { waiter: string; guests: number };
    changes: (Entry & { from: number; to: number })[];
};

export default function TableHistory({
    visit,
    session,
    screen,
}: {
    visit: number;
    session?: string;
    screen?: string;
}) {
    const [history, setHistory] = useState<History | null>();
    useLayoutEffect(() => {
        const path = screen ? '/terminal' : window.location.pathname;
        const url = `${path}/bills/${visit}/history${screen ? `?screen=${screen}` : ''}`;
        let active: AbortController;
        let timer: number;
        async function read() {
            const controller = new AbortController();
            active = controller;
            try {
                const response = await fetch(url, {
                    cache: 'no-store',
                    redirect: 'error',
                    headers: {
                        Accept: 'application/json',
                        ...(session ? { 'X-Service-Session': session } : {}),
                    },
                    signal: AbortSignal.any([
                        controller.signal,
                        AbortSignal.timeout(7000),
                    ]),
                });
                if (!response.ok) throw response;
                const data: History = await response.json();
                if (!controller.signal.aborted) setHistory(data);
            } catch {
                if (!controller.signal.aborted) setHistory(null);
            }
            if (!controller.signal.aborted)
                timer = window.setTimeout(read, 5000);
        }
        function stop() {
            active?.abort();
            window.clearTimeout(timer);
        }
        function refresh() {
            stop();
            setHistory(undefined);
            if (!document.hidden) void read();
        }
        refresh();
        document.addEventListener('visibilitychange', refresh);
        return () => {
            stop();
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [visit, session, screen]);

    return (
        <>
            <header className="border-b py-4 pr-14 pl-5 wrap-anywhere">
                <DialogTitle className="text-xl font-bold tracking-tight">
                    Table history
                </DialogTitle>
                <DialogDescription className="mt-1">
                    {history && `Table ${history.table} · `}Current visit
                </DialogDescription>
            </header>
            {history ? (
                <ol
                    aria-label="Visit timeline"
                    className="min-h-0 overflow-y-auto overscroll-contain p-5 text-sm wrap-anywhere"
                >
                    {[history.opening, ...history.changes].map(
                        (entry, index) => {
                            const opening = 'guests' in entry;
                            return (
                                <li
                                    key={index}
                                    className="relative flex gap-3 pb-6 not-last:before:absolute not-last:before:inset-y-0 not-last:before:left-4 not-last:before:border-l last:pb-0"
                                >
                                    {opening ? (
                                        <DoorOpen className="relative size-8 shrink-0 rounded-full bg-emerald-50 p-2 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300" />
                                    ) : (
                                        <UsersRound className="relative size-8 shrink-0 rounded-full bg-blue-50 p-2 text-blue-800 dark:bg-blue-950 dark:text-blue-300" />
                                    )}
                                    <div className="space-y-1">
                                        <time
                                            className="text-xs text-muted-foreground tabular-nums"
                                            dateTime={entry.time}
                                        >
                                            {new Date(
                                                entry.time,
                                            ).toLocaleString(undefined, {
                                                timeZone:
                                                    history.timeZone ?? 'UTC',
                                                dateStyle: 'medium',
                                                timeStyle: 'medium',
                                            })}
                                        </time>
                                        <h3 className="text-base font-semibold tabular-nums">
                                            {opening
                                                ? `Visit opened · ${entry.guests} ${entry.guests === 1 ? 'guest' : 'guests'}`
                                                : `Guest count · ${entry.from} → ${entry.to}`}
                                        </h3>
                                        <p>
                                            {opening ? 'Opened' : 'Changed'} by{' '}
                                            {entry.employee}
                                        </p>
                                        {opening && (
                                            <p>
                                                Initial waiter: {entry.waiter}
                                            </p>
                                        )}
                                    </div>
                                </li>
                            );
                        },
                    )}
                </ol>
            ) : (
                <p role="status" className="p-5 text-sm text-muted-foreground">
                    {history === null
                        ? 'Table history is unavailable.'
                        : 'Loading table history…'}
                </p>
            )}
        </>
    );
}
