import { History, LayoutGrid, List, Minus, Plus, X } from 'lucide-react';
import {
    useEffect,
    useLayoutEffect,
    useReducer,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useServiceFocus } from '@/hooks/use-service-focus';
import {
    billActions,
    billReducer,
    initialBill,
    type OrderRequest,
} from '@/lib/bill-state';
import { cn } from '@/lib/utils';
import BillOrders from './bill-orders';
import ServiceDrawer from './service-drawer';
import TableHistory from './table-history';

export type FloorTable = {
    id: number;
    name: string;
    capacity: number | null;
    zone: string | null;
    seatingVersion: number;
    visit?: {
        inactive: boolean;
        awaitingPayment?: boolean;
        guests: number;
        elapsed: number;
        editableId?: number;
        historyId?: number;
    };
    orderBill?: number;
    bill?: {
        id: number;
        waiter: string;
        opened: string;
        timeZone: string | null;
    };
};

type Correction = { visit: number; previous: number };
export type Seating = { table: number; guests: number } & (
    | { seatingVersion: number }
    | Correction
);

export type FloorProps = {
    session?: string;
    screen?: string;
    orderRequest: OrderRequest | undefined;
    tables: FloorTable[];
    canOpen?: boolean;
    saveSeating: (
        party: Seating,
        signal: AbortSignal,
    ) => Promise<'not-sent' | 'confirmed' | 'rejected' | 'unconfirmed'>;
};

function useLiveTables(snapshot: FloorTable[]) {
    const [tick, setTick] = useState({ snapshot, seconds: 0 });
    useEffect(() => {
        if (!snapshot.some((table) => table.visit)) return;
        const start = Date.now();
        const timer = window.setInterval(
            () => setTick({ snapshot, seconds: (Date.now() - start) / 1000 }),
            10000,
        );
        return () => window.clearInterval(timer);
    }, [snapshot]);
    if (tick.snapshot !== snapshot) return snapshot;
    return snapshot.map((table) =>
        table.visit
            ? {
                  ...table,
                  visit: {
                      ...table.visit,
                      elapsed: table.visit.elapsed + tick.seconds,
                  },
              }
            : table,
    );
}

function Party({ visit }: { visit: NonNullable<FloorTable['visit']> }) {
    const minutes = Math.floor(visit.elapsed / 60);
    return (
        <span className="tabular-nums">
            {visit.guests} {visit.guests === 1 ? 'guest' : 'guests'} ·{' '}
            {minutes >= 60 && `${Math.floor(minutes / 60)}h `}
            {minutes % 60}m
        </span>
    );
}

function InactiveNotice() {
    return (
        <span className="col-span-full mt-1 text-center text-xs font-semibold text-amber-800 dark:text-amber-300">
            Mesa inactiva · Atención en curso
        </span>
    );
}

function seats(capacity: number | null) {
    return capacity === null
        ? null
        : `${capacity} ${capacity === 1 ? 'seat' : 'seats'}`;
}

function TableSurface({
    name,
    capacity,
    visit,
    children,
}: FloorTable & { children: ReactNode }) {
    // Large banquet tables use the exact seat label rather than overlapping chairs.
    const chairs = capacity && capacity <= 8 ? capacity : 0;
    return (
        <li className="relative my-3 w-[5.25rem] self-start md:w-[clamp(7rem,10vw,9rem)]">
            <div className="relative isolate">
                {Array.from({ length: chairs }, (_, i) => {
                    const side = i % 4;
                    const offset =
                        side + 4 >= chairs ? '50%' : i < 4 ? '32%' : '68%';
                    return (
                        <span
                            key={i}
                            aria-hidden
                            className={cn(
                                'absolute -z-10 aspect-square w-[24%] -translate-1/2 rounded-lg border',
                                visit
                                    ? 'border-blue-800/15 bg-blue-100 dark:bg-blue-900'
                                    : 'border-emerald-800/15 bg-[#daeae6] dark:bg-emerald-900',
                            )}
                            style={{
                                top:
                                    side < 2
                                        ? side === 0
                                            ? '3%'
                                            : '97%'
                                        : offset,
                                left:
                                    side < 2
                                        ? offset
                                        : side === 2
                                          ? '3%'
                                          : '97%',
                            }}
                        />
                    );
                })}
                <div
                    className={cn(
                        'flex min-h-[5.25rem] flex-col items-center justify-center gap-0.5 border border-emerald-700/30 bg-[#ebfaf4] px-1 py-3 text-center text-[11px] shadow-xs md:min-h-[clamp(7rem,10vw,9rem)] md:text-xs dark:bg-emerald-950',
                        visit &&
                            'border-blue-700/30 bg-blue-50 dark:bg-blue-950',
                        visit?.awaitingPayment &&
                            'border-amber-700/30 bg-amber-50 dark:bg-amber-950',
                        capacity === 2 ? 'rounded-full' : 'rounded-[22px]',
                    )}
                >
                    <strong className="max-w-full text-lg leading-tight tracking-tight wrap-anywhere md:text-2xl">
                        {name}
                    </strong>
                    <span
                        className={cn(
                            'font-semibold',
                            visit?.awaitingPayment
                                ? 'text-amber-900 dark:text-amber-300'
                                : visit
                                  ? 'text-blue-800 dark:text-blue-300'
                                  : 'text-emerald-800 dark:text-emerald-300',
                        )}
                    >
                        {visit?.awaitingPayment
                            ? 'Awaiting payment'
                            : visit
                              ? 'Occupied'
                              : 'Available'}
                    </span>
                    {visit ? (
                        <Party visit={visit} />
                    ) : (
                        capacity !== null && (
                            <span className="text-zinc-600 dark:text-zinc-300">
                                {seats(capacity)}
                            </span>
                        )
                    )}
                </div>
            </div>
            {visit?.inactive && (
                <div className="mt-4 text-center leading-tight">
                    <InactiveNotice />
                </div>
            )}
            {children}
        </li>
    );
}

function fadeHiddenZones(row: HTMLDivElement) {
    const update = () => {
        const left = row.scrollLeft > 1;
        const right = row.scrollWidth - row.clientWidth - row.scrollLeft > 1;
        row.style.maskImage =
            left || right
                ? `linear-gradient(to right, ${left ? 'transparent' : 'black'}, black 24px, black calc(100% - 24px), ${right ? 'transparent' : 'black'})`
                : 'none';
    };
    const observer = new ResizeObserver(update);
    observer.observe(row);
    for (const button of row.children) observer.observe(button);
    row.addEventListener('scroll', update);
    return () => {
        observer.disconnect();
        row.removeEventListener('scroll', update);
    };
}

export default function ServiceFloor({
    tables: snapshot,
    session,
    screen,
    orderRequest,
    canOpen,
    saveSeating,
}: FloorProps) {
    const tables = useLiveTables(snapshot);
    const heading = useRef<HTMLHeadingElement>(null);
    const [selection, selectTable] = useState<{
        id: number;
        bill?: number;
        seatingVersion?: number;
    }>();
    const origin = useRef<{ button: HTMLButtonElement; top: number } | null>(
        null,
    );
    const noticeBar = useRef<HTMLDivElement>(null);
    useLayoutEffect(() => {
        if (selection || !origin.current) return;
        const { button, top } = origin.current;
        origin.current = null;
        if (!button.isConnected) return;
        const visibleTop = Math.max(top, noticeBar.current?.offsetHeight ?? 0);
        window.scrollBy({
            top: button.getBoundingClientRect().top - visibleTop,
            behavior: 'instant',
        });
        button.focus({ preventScroll: true });
    }, [selection]);
    const [correction, setCorrection] = useState<Correction>();
    const [guests, setGuests] = useState('');
    const [submission, setSubmission] = useState<AbortController>();
    const pending = !!submission;
    const paused = !orderRequest;
    useLayoutEffect(() => () => submission?.abort(), [submission]);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [compact, setCompact] = useState(true);
    const space = useRef<string>(undefined);
    const press = useRef<
        | {
              button: HTMLButtonElement;
              target: string;
              timer?: number;
              x: number;
              y: number;
              id: number;
          }
        | undefined
    >(undefined);
    function stopPress(block = true) {
        if (!press.current) return;
        clearTimeout(press.current.timer);
        if (block) press.current = undefined;
    }
    useLayoutEffect(() => {
        const cancel = () => {
            space.current = undefined;
            stopPress();
        };
        if (paused) return;
        window.addEventListener('blur', cancel);
        return () => {
            cancel();
            window.removeEventListener('blur', cancel);
        };
    }, [paused]);
    const target = tables.find((table) => table.id === selection?.id);
    const bill = target?.orderBill ?? target?.bill?.id;
    // A pending opening may see its own visit before the receipt arrives.
    const openingVersion = selection?.seatingVersion;
    const lostOpening =
        openingVersion !== undefined &&
        !pending &&
        (!canOpen ||
            !!target?.visit ||
            target?.seatingVersion !== openingVersion);
    const lostCorrection =
        !!correction && correction.visit !== target?.visit?.editableId;
    const lostSelection =
        !!selection &&
        (!target ||
            lostOpening ||
            (selection.bill !== undefined
                ? selection.bill !== bill
                : lostCorrection));
    const current = lostSelection ? undefined : target;
    const selectedBill = current?.visit && selection?.bill;
    const [state, dispatch] = useReducer(billReducer, initialBill);
    if (state.bill !== selectedBill)
        dispatch({ type: 'select', bill: selectedBill });
    const visit =
        current?.visit && selectedBill
            ? {
                  seatingVersion: current.seatingVersion,
                  guests: current.visit.guests,
                  awaitingPayment: !!current.visit.awaitingPayment,
                  canOrder: current.orderBill === selectedBill,
              }
            : undefined;
    const actions =
        visit &&
        current &&
        billActions(state, visit, current.name, !!current.bill);
    // An in-flight save owns the transport. Keep its read-only progress visible
    // until it settles; only then can a ticket read unblock further edits.
    const waitingForBill = !pending && !!actions && !actions.canEditGuests;
    const guestPaused = paused || waitingForBill;
    const guestFocus = useServiceFocus(guestPaused);
    useLayoutEffect(() => {
        if (!lostSelection && !lostCorrection) return;
        setSubmission(undefined);
        setCorrection(undefined);
        // Payment can end guest editing without ending access to the bill.
        if (lostSelection) {
            selectTable(undefined);
            setNotice('This table changed. Check the updated floor.');
        }
    }, [lostSelection, lostCorrection]);
    function editGuests(visit: NonNullable<FloorTable['visit']>) {
        if (!visit.editableId) return;
        setCompact(true);
        setCorrection({ visit: visit.editableId, previous: visit.guests });
        setGuests(String(visit.guests));
        setError('');
        setNotice('');
    }
    function dismiss() {
        setCorrection(undefined);
        if (!selection?.bill) selectTable(undefined);
    }
    function history(table: FloorTable, trigger: ReactNode) {
        const visit = table.visit?.historyId;
        if (!visit) return null;
        return (
            <Dialog key={visit}>
                <DialogTrigger asChild>{trigger}</DialogTrigger>
                <DialogContent
                    overlayClassName="bg-black/45"
                    className="flex max-h-[90dvh] flex-col gap-0 overflow-hidden rounded-2xl border-none bg-white p-0 text-zinc-900 sm:max-w-md dark:bg-zinc-900 dark:text-zinc-100 [&>button:last-child]:top-2 [&>button:last-child]:right-2 [&>button:last-child]:grid [&>button:last-child]:size-11 [&>button:last-child]:place-items-center"
                >
                    <TableHistory
                        visit={visit}
                        session={session}
                        screen={screen}
                    />
                </DialogContent>
            </Dialog>
        );
    }
    function action(table: FloorTable) {
        const ticket = table.orderBill ?? table.bill?.id;
        const visit = ticket ?? table.visit?.editableId;
        const triggerClass =
            'absolute inset-0 cursor-pointer touch-manipulation rounded-2xl select-none [-webkit-touch-callout:none] hover:ring-2 hover:ring-orange-500 focus-visible:ring-2 focus-visible:ring-orange-500 active:bg-orange-500/10 aria-expanded:ring-2 aria-expanded:ring-orange-600';
        if (table.visit && !visit) {
            return history(
                table,
                <button
                    className={triggerClass}
                    disabled={pending || paused}
                    aria-label={`View table history · ${table.name}`}
                />,
            );
        }
        if (!table.visit && !canOpen) return null;
        const target = `${table.id}:${visit}:${table.seatingVersion}`;
        function manage() {
            if (!table.visit?.editableId) return;
            selectTable({ id: table.id });
            editGuests(table.visit);
        }
        return (
            <button
                aria-expanded={table.id === selection?.id}
                disabled={pending || paused}
                className={triggerClass}
                aria-label={`${table.orderBill ? 'Open menu' : table.bill ? 'View bill details' : table.visit ? 'Update guest count' : 'Open bill'} · ${table.name}`}
                aria-description={
                    table.visit?.editableId
                        ? 'Hold to edit guests, or press Shift+Enter.'
                        : undefined
                }
                onContextMenu={(e) => {
                    if (table.visit?.editableId) e.preventDefault();
                }}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' && e.repeat) {
                        e.preventDefault();
                        return;
                    }
                    if (e.key === ' ' && !e.repeat) space.current = target;
                    if (
                        table.visit?.editableId &&
                        e.shiftKey &&
                        e.key === 'Enter'
                    ) {
                        e.preventDefault();
                        manage();
                    }
                }}
                onKeyUp={(e) => {
                    // Space activates on release, possibly after a floor refresh.
                    if (e.key !== ' ') return;
                    if (space.current !== target) e.preventDefault();
                    space.current = undefined;
                }}
                onPointerDown={(e) => {
                    stopPress();
                    const el = e.currentTarget;
                    if (el.disabled || !e.isPrimary || e.button !== 0) return;
                    press.current = {
                        button: el,
                        target,
                        id: e.pointerId,
                        x: e.clientX,
                        y: e.clientY,
                    };
                    if (!table.visit?.editableId) return;
                    el.setPointerCapture(e.pointerId);
                    press.current.timer = window.setTimeout(() => {
                        stopPress();
                        if (el.isConnected) manage();
                    }, 480);
                }}
                onPointerMove={(e) => {
                    const p = press.current;
                    if (
                        p &&
                        p.id === e.pointerId &&
                        Math.hypot(p.x - e.clientX, p.y - e.clientY) > 10
                    )
                        stopPress();
                }}
                onPointerUp={() => stopPress(false)}
                onPointerCancel={() => stopPress()}
                onClick={(event) => {
                    // A touch can end on a replacement control or a new visit at the same table.
                    const start = press.current;
                    stopPress();
                    if (
                        event.detail &&
                        (start?.button !== event.currentTarget ||
                            start.target !== target)
                    )
                        return;
                    if (table.visit && !ticket) return manage();
                    if (table.visit) {
                        const button = event.currentTarget;
                        origin.current = {
                            button,
                            top: button.getBoundingClientRect().top,
                        };
                    }
                    setGuests('');
                    setCorrection(undefined);
                    setError('');
                    setNotice('');
                    selectTable(
                        ticket
                            ? { id: table.id, bill: ticket }
                            : {
                                  id: table.id,
                                  seatingVersion: table.seatingVersion,
                              },
                    );
                }}
            />
        );
    }
    const [view, setView] = useState('Floor');
    const [selected, setSelected] = useState<string | null>();
    const groups = Map.groupBy(tables, (table) => table.zone);
    const zones = [...groups.keys()].sort((a, b) =>
        a === null
            ? 1
            : b === null
              ? -1
              : a.localeCompare(b, undefined, { numeric: true }),
    );
    const zone =
        selected !== undefined && groups.has(selected) ? selected : undefined;
    const visible = zone === undefined ? tables : groups.get(zone)!;

    const banner = notice && (
        <div className="col-span-full flex items-center gap-2 rounded-xl bg-amber-50 py-1 pr-1 pl-3 text-sm text-amber-900">
            <p role="status" className="flex-1 wrap-anywhere">
                {notice}
            </p>
            <Button
                variant="ghost"
                className="size-11 rounded-full"
                aria-label="Dismiss notice"
                onClick={() => setNotice('')}
            >
                <X />
            </Button>
        </div>
    );
    const back = correction && (
        <Button
            type="button"
            variant="outline"
            className="h-12 rounded-xl"
            disabled={pending}
            onClick={dismiss}
        >
            Cancel
        </Button>
    );
    const intent =
        correction ??
        (openingVersion !== undefined && { seatingVersion: openingVersion });
    const seating =
        current &&
        intent &&
        (correction &&
        !pending &&
        (current.visit?.editableId !== correction.visit ||
            current.visit.guests !== correction.previous) ? (
            <>
                <p role="alert">
                    This table changed. Go back to see the latest details.
                </p>
                {back}
            </>
        ) : (
            <form
                {...guestFocus}
                className="grid gap-3"
                onSubmit={async (event) => {
                    event.preventDefault();
                    if (
                        guestPaused ||
                        pending ||
                        document.body.inert ||
                        document.hidden
                    )
                        return;
                    const controller = new AbortController();
                    setSubmission(controller);
                    setError('');
                    const signal = AbortSignal.any([
                        controller.signal,
                        AbortSignal.timeout(10000),
                    ]);
                    try {
                        const saved = await saveSeating(
                            {
                                table: current.id,
                                guests: Number(guests),
                                ...intent,
                            },
                            signal,
                        );
                        if (controller.signal.aborted) return;
                        if (saved === 'not-sent') return;
                        if (saved === 'unconfirmed') throw new Error();
                        if (saved === 'rejected' && correction) {
                            setError(
                                'Guest count not saved. Check the latest table details.',
                            );
                            return;
                        }
                        if (saved === 'rejected')
                            setNotice(
                                `Table ${current.name} changed. Check the updated floor.`,
                            );
                        dismiss();
                    } catch {
                        if (controller.signal.aborted) return;
                        if (signal.aborted && heading.current) {
                            selectTable(undefined);
                            // Reload the current GET without replaying the uncertain write.
                            window.location.reload();
                            return;
                        }
                        setError(
                            'Could not confirm the bill. Refresh the floor before trying again.',
                        );
                    } finally {
                        if (!controller.signal.aborted)
                            setSubmission(undefined);
                    }
                }}
            >
                <Label
                    htmlFor="guests"
                    className={correction ? 'text-lg font-semibold' : undefined}
                >
                    Guest count
                    {guestPaused && (
                        <span
                            role="status"
                            className="text-xs text-amber-800 dark:text-amber-300"
                        >
                            Updating…
                        </span>
                    )}
                </Label>
                {correction && (
                    <p className="text-muted-foreground">
                        {current.capacity && `${seats(current.capacity)} · `}
                        This does not change the bill.
                    </p>
                )}
                <div
                    className={
                        correction
                            ? 'flex items-center rounded-full border bg-zinc-100 dark:bg-zinc-800'
                            : undefined
                    }
                >
                    {correction && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="size-11 rounded-full"
                            aria-label="Decrease guest count"
                            disabled={
                                guestPaused || pending || Number(guests) <= 1
                            }
                            onClick={() =>
                                setGuests(String(Math.ceil(Number(guests)) - 1))
                            }
                        >
                            <Minus />
                        </Button>
                    )}
                    <Input
                        id="guests"
                        data-service-focus={`guests:${current.id}:${correction?.visit ?? openingVersion}`}
                        required
                        type="number"
                        min={1}
                        max={2147483647}
                        inputMode="numeric"
                        value={guests}
                        onChange={(e) => setGuests(e.target.value)}
                        readOnly={guestPaused || pending}
                        className={
                            correction
                                ? 'h-12 [appearance:textfield] border-0 bg-transparent text-center text-lg font-semibold shadow-none [&::-webkit-inner-spin-button]:appearance-none'
                                : 'h-12'
                        }
                    />
                    {correction && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="size-11 rounded-full"
                            aria-label="Increase guest count"
                            disabled={
                                guestPaused ||
                                pending ||
                                Number(guests) >= 2147483647
                            }
                            onClick={() =>
                                setGuests(
                                    String(
                                        Math.max(
                                            1,
                                            Math.floor(Number(guests)) + 1,
                                        ),
                                    ),
                                )
                            }
                        >
                            <Plus />
                        </Button>
                    )}
                </div>
                {current.capacity !== null &&
                    Number(guests) > current.capacity && (
                        <p
                            role="status"
                            className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900"
                        >
                            This party exceeds the table’s capacity.{' '}
                            {correction
                                ? 'You can still save.'
                                : 'You can still open the bill.'}
                        </p>
                    )}
                {error && (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                )}
                <div className="sticky bottom-0 flex gap-2 bg-white py-2 dark:bg-zinc-900 [&>button]:flex-1 [&>button]:rounded-full">
                    {back}
                    <Button
                        disabled={
                            guestPaused ||
                            pending ||
                            Number(guests) === correction?.previous
                        }
                        className="h-12 rounded-xl bg-orange-700 text-white hover:bg-orange-800"
                    >
                        {correction
                            ? pending
                                ? 'Saving…'
                                : 'Save'
                            : pending
                              ? 'Opening…'
                              : 'Open bill'}
                    </Button>
                </div>
            </form>
        ));
    const details = current?.visit && (
        <>
            {current.visit.inactive && <InactiveNotice />}
            <p>
                {current.zone ?? 'No zone'} · <Party visit={current.visit} />
            </p>
            {current.bill && (
                <p>
                    Bill #{current.bill.id} · {current.bill.waiter} · Opened{' '}
                    {new Date(current.bill.opened).toLocaleString(undefined, {
                        timeZone: current.bill.timeZone ?? 'UTC',
                        dateStyle: 'medium',
                        timeStyle: 'short',
                    })}
                </p>
            )}
        </>
    );
    return (
        <div
            data-service-floor
            className="flex min-h-0 min-w-0 flex-1 flex-col lg:flex-row has-[section[data-workspace]]:[&>div]:hidden"
        >
            <div className="flex min-w-0 flex-1 flex-col gap-4 p-3 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2
                        ref={heading}
                        className="text-2xl font-bold tracking-tight md:text-3xl"
                    >
                        Tables
                    </h2>
                    <p
                        role="status"
                        className="flex items-center gap-2 text-xs text-zinc-600 md:text-sm dark:text-zinc-300"
                    >
                        {paused ? (
                            'Updating…'
                        ) : (
                            <span className="size-2 rounded-full bg-emerald-600" />
                        )}
                        {visible.filter((table) => !table.visit).length} free /{' '}
                        {visible.length} total
                    </p>
                </div>
                {tables.some((t) => t.orderBill && t.visit?.editableId) && (
                    <p className="text-sm text-zinc-600 dark:text-zinc-300">
                        Tap an occupied table to order. Hold to edit guests.
                    </p>
                )}
                {current && !correction && !current.visit && canOpen && (
                    <Dialog
                        open
                        onOpenChange={(open) => {
                            if (!open && !pending) dismiss();
                        }}
                    >
                        <DialogContent
                            closeDisabled={pending}
                            className="max-h-[90dvh] w-[calc(100%-2rem)] overflow-auto rounded-2xl bg-white p-5 text-zinc-900 sm:max-w-sm dark:bg-zinc-900 dark:text-zinc-100"
                        >
                            <DialogTitle className="pr-6 wrap-anywhere">
                                Open bill · Table {current.name}
                            </DialogTitle>
                            <DialogDescription className="wrap-anywhere">
                                {current.zone ?? 'No zone'}{' '}
                                {current.capacity &&
                                    `· ${seats(current.capacity)}`}
                            </DialogDescription>
                            {seating}
                        </DialogContent>
                    </Dialog>
                )}
                {tables.length === 0 ? (
                    <>
                        {banner}
                        <p className="grid flex-1 place-content-center rounded-[20px] border border-zinc-200 bg-white p-6 text-center text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300">
                            No active tables at this branch.
                        </p>
                    </>
                ) : (
                    <>
                        <div
                            ref={notice ? noticeBar : undefined}
                            className={cn(
                                'sticky top-0 z-10 -mx-3 -my-2 grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 bg-[#f6f7f8] px-3 py-2 md:gap-3 dark:bg-zinc-950',
                                !notice && 'md:static',
                            )}
                        >
                            <div
                                ref={fadeHiddenZones}
                                role="group"
                                aria-label="Filter by zone"
                                className="flex min-w-0 scroll-px-6 [scrollbar-width:thin] gap-1 overflow-x-auto overscroll-x-contain md:gap-1.5"
                            >
                                {[undefined, ...zones].map((value) => (
                                    <Button
                                        key={JSON.stringify(value) ?? 'all'}
                                        variant="ghost"
                                        className="h-11 max-w-full min-w-11 shrink-0 rounded-full border border-zinc-200 bg-white px-2 text-xs font-semibold hover:bg-zinc-100 focus-visible:ring-inset aria-pressed:border-zinc-800 aria-pressed:bg-zinc-800 aria-pressed:text-white max-[340px]:px-1.5 sm:px-3 md:px-4 md:text-sm dark:border-zinc-700 dark:bg-zinc-900 dark:aria-pressed:bg-white dark:aria-pressed:text-zinc-900"
                                        aria-pressed={zone === value}
                                        onClick={(event) => {
                                            event.currentTarget.scrollIntoView({
                                                block: 'nearest',
                                                inline: 'nearest',
                                            });
                                            setSelected(value);
                                            heading.current?.scrollIntoView({
                                                block: 'nearest',
                                            });
                                        }}
                                    >
                                        <span
                                            className="truncate"
                                            title={value ?? undefined}
                                        >
                                            {value === undefined
                                                ? 'All zones'
                                                : (value ?? 'No zone')}
                                        </span>
                                    </Button>
                                ))}
                            </div>
                            <div
                                role="group"
                                aria-label="Table view"
                                className="flex shrink-0 gap-0.5 rounded-2xl bg-[#e9ebee] p-0.5 sm:p-1 dark:bg-zinc-800"
                            >
                                {Object.entries({
                                    Floor: LayoutGrid,
                                    List,
                                }).map(([option, Icon]) => (
                                    <Button
                                        key={option}
                                        variant="ghost"
                                        title={option}
                                        aria-pressed={view === option}
                                        className="h-11 rounded-xl text-xs font-semibold hover:bg-white/50 aria-pressed:bg-white aria-pressed:shadow-sm max-sm:w-11 sm:has-[>svg]:px-4 md:text-sm dark:hover:bg-zinc-700 dark:aria-pressed:bg-zinc-600"
                                        onClick={() => {
                                            setView(option);
                                            heading.current?.scrollIntoView({
                                                block: 'nearest',
                                            });
                                        }}
                                    >
                                        <Icon className="size-5 sm:hidden" />
                                        <span className="max-sm:sr-only">
                                            {option}
                                        </span>
                                    </Button>
                                ))}
                            </div>
                            {banner}
                        </div>
                        {view === 'List' ? (
                            <ul className="grid gap-2">
                                {visible.map((table) => (
                                    <li
                                        key={table.name}
                                        className="relative grid min-h-16 grid-cols-[1fr_auto_auto] items-center gap-x-3 rounded-2xl border border-zinc-200 bg-white p-3 text-sm wrap-anywhere md:grid-cols-4 md:px-5 md:text-base dark:border-zinc-800 dark:bg-zinc-900"
                                    >
                                        <strong>{table.name}</strong>
                                        <span className="col-start-1 row-start-2 text-xs text-zinc-600 md:col-auto md:row-auto md:text-sm dark:text-zinc-300">
                                            {table.zone ?? 'No zone'}
                                        </span>
                                        <span className="row-span-2 text-xs font-medium md:row-auto md:text-sm">
                                            {table.visit ? (
                                                <Party visit={table.visit} />
                                            ) : (
                                                seats(table.capacity)
                                            )}
                                        </span>
                                        <span
                                            className={cn(
                                                'row-span-2 flex items-center gap-1.5 justify-self-end rounded-full px-2.5 py-1.5 text-xs font-semibold md:row-auto md:text-sm',
                                                table.visit?.awaitingPayment
                                                    ? 'bg-amber-50 text-amber-900 dark:bg-amber-950 dark:text-amber-300'
                                                    : table.visit
                                                      ? 'bg-blue-50 text-blue-800 dark:bg-blue-950 dark:text-blue-300'
                                                      : 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
                                            )}
                                        >
                                            <span className="size-2 rounded-full bg-current" />
                                            {table.visit?.awaitingPayment
                                                ? 'Awaiting payment'
                                                : table.visit
                                                  ? 'Occupied'
                                                  : 'Available'}
                                        </span>
                                        {table.visit?.inactive && (
                                            <InactiveNotice />
                                        )}
                                        {action(table)}
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <div className="grid grow divide-y-2 divide-dashed divide-zinc-200 overflow-clip rounded-[20px] border border-zinc-200 bg-white bg-[radial-gradient(#e4e7eb_0.8px,transparent_1px)] bg-size-[15px_15px] dark:divide-zinc-700 dark:border-zinc-800 dark:bg-zinc-900 dark:bg-[radial-gradient(#34343a_0.8px,transparent_1px)]">
                                {(zone === undefined ? zones : [zone]).map(
                                    (value) => (
                                        <section
                                            key={JSON.stringify(value)}
                                            className="flex min-h-44 flex-col px-1 py-3 even:bg-emerald-50/35 md:px-4 dark:even:bg-emerald-900/10"
                                        >
                                            <h3 className="px-2 text-xs font-semibold tracking-wide wrap-anywhere text-zinc-600 md:text-sm dark:text-zinc-300">
                                                {value ?? 'No zone'}
                                            </h3>
                                            <ul className="grid grow grid-cols-[repeat(auto-fit,minmax(6.625rem,1fr))] place-items-center content-start gap-y-4 py-3 md:grid-cols-[repeat(auto-fit,minmax(13rem,1fr))]">
                                                {groups
                                                    .get(value)!
                                                    .map((table) => (
                                                        <TableSurface
                                                            key={table.name}
                                                            {...table}
                                                        >
                                                            {action(table)}
                                                        </TableSurface>
                                                    ))}
                                            </ul>
                                        </section>
                                    ),
                                )}
                            </div>
                        )}
                    </>
                )}
            </div>
            {current?.visit &&
                correction &&
                !lostCorrection &&
                (!waitingForBill ||
                    (actions?.stale &&
                        actions.displayable &&
                        !actions.recovery)) && (
                    <ServiceDrawer
                        label="table"
                        compact={compact}
                        disabled={pending}
                        toggle={() => setCompact(!compact)}
                        dismiss={dismiss}
                        closeDisabled={pending}
                    >
                        <div className="min-h-0 overflow-y-auto overscroll-contain px-5 pb-3 text-sm">
                            <div className="flex items-center justify-between gap-2 lg:pr-8">
                                <DialogTitle className="flex min-w-0 items-center gap-2 text-2xl tracking-tight">
                                    Table {current.name}
                                    <span className="rounded-full bg-emerald-50 px-3 py-1 text-xs text-emerald-800">
                                        Open
                                    </span>
                                </DialogTitle>
                                {history(
                                    current,
                                    <Button
                                        variant="ghost"
                                        aria-label="View table history"
                                        className="-mr-3 h-11 text-orange-700 dark:text-orange-400"
                                        disabled={pending || guestPaused}
                                    >
                                        <History />
                                        History
                                    </Button>,
                                )}
                            </div>
                            <DialogDescription asChild>
                                <div className="mb-2 space-y-1 text-xs leading-relaxed">
                                    {details}
                                </div>
                            </DialogDescription>
                            <div className="border-t pt-2">{seating}</div>
                        </div>
                    </ServiceDrawer>
                )}
            {current?.visit && selection?.bill && visit && actions && (
                <BillOrders
                    key={selection.bill}
                    state={state}
                    dispatch={dispatch}
                    actions={actions}
                    bill={selection.bill}
                    inactive={current.visit.inactive}
                    canViewDetails={!!current.bill}
                    visit={visit}
                    request={orderRequest}
                    seatingPending={pending}
                    table={current.name}
                    editGuests={
                        current.visit.editableId && actions.canEditGuests
                            ? () => editGuests(current.visit!)
                            : undefined
                    }
                    close={(cancelled) => {
                        if (cancelled) {
                            setNotice(
                                `Bill #${selection.bill} cancelled · Table ${current.name}`,
                            );
                        } else setCorrection(undefined);
                        // The floor may have already moved on to another visit.
                        selectTable((active) =>
                            active === selection ? undefined : active,
                        );
                    }}
                >
                    {details}
                    {history(
                        current,
                        <Button
                            variant="ghost"
                            className="mr-5 -ml-3 h-11 text-orange-700 dark:text-orange-400"
                            disabled={pending}
                        >
                            <History />
                            View table history
                        </Button>,
                    )}
                </BillOrders>
            )}
        </div>
    );
}
