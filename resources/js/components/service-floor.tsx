import { LayoutGrid, List } from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type FloorTable = {
    name: string;
    capacity: number | null;
    zone: string | null;
};

function seats(capacity: number | null) {
    return capacity === null
        ? null
        : `${capacity} ${capacity === 1 ? 'seat' : 'seats'}`;
}

function TableSurface({ name, capacity }: FloorTable) {
    // Large banquet tables use the exact seat label rather than overlapping chairs.
    const chairs = capacity && capacity <= 8 ? capacity : 0;
    return (
        <li className="relative isolate my-3 w-[5.25rem] md:w-[clamp(7rem,10vw,9rem)]">
            {Array.from({ length: chairs }, (_, i) => {
                const side = i % 4;
                const offset =
                    side + 4 >= chairs ? '50%' : i < 4 ? '32%' : '68%';
                return (
                    <span
                        key={i}
                        aria-hidden
                        className="absolute -z-10 aspect-square w-[24%] -translate-1/2 rounded-lg border border-emerald-800/15 bg-[#daeae6] dark:bg-emerald-900"
                        style={{
                            top:
                                side < 2 ? (side === 0 ? '3%' : '97%') : offset,
                            left: side < 2 ? offset : side === 2 ? '3%' : '97%',
                        }}
                    />
                );
            })}
            <div
                className={cn(
                    'flex min-h-[5.25rem] flex-col items-center justify-center gap-0.5 border border-emerald-700/30 bg-[#ebfaf4] px-1 py-3 text-center text-[11px] shadow-xs md:min-h-[clamp(7rem,10vw,9rem)] md:text-xs dark:bg-emerald-950',
                    capacity === 2 ? 'rounded-full' : 'rounded-[22px]',
                )}
            >
                <strong className="max-w-full text-lg leading-tight tracking-tight wrap-anywhere md:text-2xl">
                    {name}
                </strong>
                <span className="font-semibold text-emerald-800 dark:text-emerald-300">
                    Available
                </span>
                {capacity !== null && (
                    <span className="text-zinc-600 dark:text-zinc-300">
                        {seats(capacity)}
                    </span>
                )}
            </div>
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

export default function ServiceFloor({ tables }: { tables: FloorTable[] }) {
    const heading = useRef<HTMLHeadingElement>(null);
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
        <div className="flex flex-1 flex-col gap-4 p-3 md:p-6">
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
                    {visible.length} free / {visible.length} total
                </p>
            </div>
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
                            {Object.entries({ Floor: LayoutGrid, List }).map(
                                ([option, Icon]) => (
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
                                ),
                            )}
                        </div>
                    </div>
                    {view === 'List' ? (
                        <ul className="grid gap-2">
                            {visible.map((table) => (
                                <li
                                    key={table.name}
                                    className="grid min-h-16 grid-cols-[1fr_auto_auto] items-center gap-x-3 rounded-2xl border border-zinc-200 bg-white p-3 text-sm wrap-anywhere md:grid-cols-4 md:px-5 md:text-base dark:border-zinc-800 dark:bg-zinc-900"
                                >
                                    <strong>{table.name}</strong>
                                    <span className="col-start-1 row-start-2 text-xs text-zinc-600 md:col-auto md:row-auto md:text-sm dark:text-zinc-300">
                                        {table.zone ?? 'No zone'}
                                    </span>
                                    <span className="row-span-2 text-xs font-medium md:row-auto md:text-sm">
                                        {seats(table.capacity)}
                                    </span>
                                    <span className="row-span-2 flex items-center gap-1.5 justify-self-end rounded-full bg-emerald-50 px-2.5 py-1.5 text-xs font-semibold text-emerald-800 md:row-auto md:text-sm dark:bg-emerald-950 dark:text-emerald-300">
                                        <span className="size-2 rounded-full bg-emerald-600" />
                                        Available
                                    </span>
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
                                            {groups.get(value)!.map((table) => (
                                                <TableSurface
                                                    key={table.name}
                                                    {...table}
                                                />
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
    );
}
