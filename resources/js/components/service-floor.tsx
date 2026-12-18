import { LayoutGrid, List } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import BillOrders, { type OrderRequest } from './bill-orders';

export type FloorTable = {
    id: number;
    name: string;
    capacity: number | null;
    zone: string | null;
    visit?: {
        inactive: boolean;
        guests: number;
        elapsed: number;
        editableId?: number;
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
export type Seating = { table: number; guests: number } & Partial<Correction>;

export type FloorProps = {
    orderRequest: OrderRequest;
    tables: FloorTable[];
    canOpen?: boolean;
    saveSeating: (party: Seating, signal: AbortSignal) => Promise<boolean>;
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
                        capacity === 2 ? 'rounded-full' : 'rounded-[22px]',
                    )}
                >
                    <strong className="max-w-full text-lg leading-tight tracking-tight wrap-anywhere md:text-2xl">
                        {name}
                    </strong>
                    <span
                        className={cn(
                            'font-semibold',
                            visit
                                ? 'text-blue-800 dark:text-blue-300'
                                : 'text-emerald-800 dark:text-emerald-300',
                        )}
                    >
                        {visit ? 'Occupied' : 'Available'}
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
    orderRequest,
    canOpen,
    saveSeating,
}: FloorProps) {
    const tables = useLiveTables(snapshot);
    const heading = useRef<HTMLHeadingElement>(null);
    const [tableId, selectTable] = useState<number>();
    const [correction, setCorrection] = useState<Correction>();
    const [guests, setGuests] = useState('');
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const current = tables.find((table) => table.id === tableId);
    function editGuests(visit: NonNullable<FloorTable['visit']>) {
        if (!visit.editableId) return;
        setCorrection({ visit: visit.editableId, previous: visit.guests });
        setGuests(String(visit.guests));
        setError('');
        setNotice('');
    }
    function dismiss() {
        setCorrection(undefined);
        if (!correction || !(current?.bill || current?.orderBill))
            selectTable(undefined);
    }
    function action(table: FloorTable) {
        if (
            table.visit
                ? !table.bill && !table.orderBill && !table.visit.editableId
                : !canOpen
        )
            return null;
        return (
            <button
                aria-expanded={table.id === tableId}
                className="absolute inset-0 cursor-pointer rounded-2xl hover:ring-2 hover:ring-orange-500 focus-visible:ring-2 focus-visible:ring-orange-500 aria-expanded:ring-2 aria-expanded:ring-orange-600"
                aria-label={`${table.bill ? 'View bill details' : table.orderBill ? 'Take orders' : table.visit ? 'Update guest count' : 'Open bill'} · ${table.name}`}
                onClick={() => {
                    if (
                        table.id === tableId &&
                        (table.bill || table.orderBill)
                    ) {
                        document
                            .getElementById('order-ticket')
                            ?.scrollIntoView({ block: 'nearest' });
                        return;
                    }
                    setGuests('');
                    setCorrection(undefined);
                    setError('');
                    setNotice('');
                    selectTable(table.id);
                    if (table.visit && !table.bill && !table.orderBill)
                        editGuests(table.visit);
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

    return (
        <div className="flex min-w-0 flex-1 flex-col lg:flex-row has-[section[data-catalog]]:[&>div]:hidden">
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
                        <span className="size-2 rounded-full bg-emerald-600" />
                        {visible.filter((table) => !table.visit).length} free /{' '}
                        {visible.length} total
                    </p>
                </div>
                {notice && (
                    <p
                        role="status"
                        className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900"
                    >
                        {notice}
                    </p>
                )}
                {current && (correction || (!current.visit && canOpen)) && (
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
                                {correction
                                    ? 'Update guest count'
                                    : 'Open bill'}{' '}
                                · Table {current.name}
                            </DialogTitle>
                            <DialogDescription className="wrap-anywhere">
                                {current.zone ?? 'No zone'}{' '}
                                {current.capacity &&
                                    `· ${seats(current.capacity)}`}
                            </DialogDescription>
                            {current.visit?.inactive && <InactiveNotice />}
                            {correction &&
                            !pending &&
                            (current.visit?.editableId !== correction.visit ||
                                current.visit.guests !==
                                    correction.previous) ? (
                                <p role="alert">
                                    This table changed. Close and reopen it to
                                    see the latest details.
                                </p>
                            ) : (
                                <form
                                    className="grid gap-3"
                                    onSubmit={async (event) => {
                                        event.preventDefault();
                                        if (pending) return;
                                        setPending(true);
                                        setError('');
                                        const signal =
                                            AbortSignal.timeout(10000);
                                        try {
                                            const saved = await saveSeating(
                                                {
                                                    table: current.id,
                                                    guests: Number(guests),
                                                    ...correction,
                                                },
                                                signal,
                                            );
                                            if (!saved && correction) {
                                                setError(
                                                    'Guest count not saved. Check the latest table details.',
                                                );
                                                return;
                                            }
                                            if (!saved)
                                                setNotice(
                                                    `${current.name} is no longer available. Check the updated floor.`,
                                                );
                                            dismiss();
                                        } catch {
                                            if (
                                                signal.aborted &&
                                                heading.current
                                            ) {
                                                selectTable(undefined);
                                                // Reload the current GET without replaying the uncertain write.
                                                window.location.reload();
                                                return;
                                            }
                                            setError(
                                                'Could not confirm the bill. Refresh the floor before trying again.',
                                            );
                                        } finally {
                                            setPending(false);
                                        }
                                    }}
                                >
                                    <Label htmlFor="guests">Guest count</Label>
                                    <Input
                                        id="guests"
                                        required
                                        type="number"
                                        min={1}
                                        max={2147483647}
                                        inputMode="numeric"
                                        value={guests}
                                        onChange={(e) =>
                                            setGuests(e.target.value)
                                        }
                                        readOnly={pending}
                                        className="h-12"
                                    />
                                    {current.capacity !== null &&
                                        Number(guests) > current.capacity && (
                                            <p
                                                role="status"
                                                className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900"
                                            >
                                                This party exceeds the table’s
                                                capacity.{' '}
                                                {correction
                                                    ? 'You can still save.'
                                                    : 'You can still open the bill.'}
                                            </p>
                                        )}
                                    {error && (
                                        <p
                                            role="alert"
                                            className="text-sm text-destructive"
                                        >
                                            {error}
                                        </p>
                                    )}
                                    <div className="flex gap-2 [&>button]:flex-1">
                                        {correction && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                className="h-12 rounded-xl"
                                                disabled={pending}
                                                onClick={dismiss}
                                            >
                                                Cancel
                                            </Button>
                                        )}
                                        <Button
                                            disabled={
                                                pending ||
                                                Number(guests) ===
                                                    correction?.previous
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
                            )}
                        </DialogContent>
                    </Dialog>
                )}
                {tables.length === 0 ? (
                    <p className="grid flex-1 place-content-center rounded-[20px] border border-zinc-200 bg-white p-6 text-center text-zinc-600 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-300">
                        No active tables at this branch.
                    </p>
                ) : (
                    <>
                        <div className="sticky top-0 z-10 -mx-3 -my-2 flex items-center justify-between gap-2 bg-[#f6f7f8] px-3 py-2 md:static md:gap-3 dark:bg-zinc-950">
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
                                                table.visit
                                                    ? 'bg-blue-50 text-blue-800 dark:bg-blue-950 dark:text-blue-300'
                                                    : 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
                                            )}
                                        >
                                            <span className="size-2 rounded-full bg-current" />
                                            {table.visit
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
            {current?.visit && (current.bill || current.orderBill) && (
                <BillOrders
                    key={`${current.bill?.id}:${current.orderBill}`}
                    bill={current.orderBill ?? current.bill!.id}
                    request={orderRequest}
                    table={current.name}
                    editGuests={
                        current.visit.editableId
                            ? () => editGuests(current.visit!)
                            : undefined
                    }
                    close={() => {
                        selectTable(undefined);
                        heading.current?.scrollIntoView({ block: 'nearest' });
                    }}
                >
                    {current.visit.inactive && <InactiveNotice />}
                    <p>
                        {current.zone ?? 'No zone'} ·{' '}
                        <Party visit={current.visit} />
                    </p>
                    {current.bill && (
                        <p>
                            Bill #{current.bill.id} · {current.bill.waiter} ·
                            Opened{' '}
                            {new Date(current.bill.opened).toLocaleString(
                                undefined,
                                {
                                    timeZone: current.bill.timeZone ?? 'UTC',
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                },
                            )}
                        </p>
                    )}
                </BillOrders>
            )}
        </div>
    );
}
