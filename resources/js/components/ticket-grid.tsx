import { ArrowDown, ArrowUp, Clock3 } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { layoutTickets, type Stack } from '@/components/ticket-layout';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type Ticket = {
    id: string;
    table: string;
    station: string;
    order: number;
    round: number;
    elapsedMs: number;
    lines: {
        name: string;
        quantity: number;
        note: string | null;
        status: string;
    }[];
};

function wait(ms: number) {
    const seconds = Math.floor(ms / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

function DishLine({
    line,
    inactive,
}: {
    line: Ticket['lines'][number];
    inactive: boolean;
}) {
    const ready = line.status === 'Ready';
    return (
        <li
            className={cn(
                'grid grid-cols-[1fr_auto] items-center gap-x-2 gap-y-1 border-t border-stone-200 px-2 py-2 @max-[11rem]/dishes:grid-cols-1 @max-[11rem]/dishes:gap-y-0 @max-[11rem]/dishes:py-0 @sm/dishes:px-4 @sm/dishes:py-2.5',
                inactive && 'invisible absolute inset-x-0 top-0',
            )}
        >
            <p
                className={cn(
                    'flex items-center gap-2 text-base leading-6 font-semibold @sm/dishes:text-lg',
                    ready && 'text-stone-600',
                )}
            >
                <b
                    className={cn(
                        'min-w-8 shrink-0 rounded-lg px-1 text-center text-base leading-7',
                        ready
                            ? 'bg-emerald-50 text-emerald-800'
                            : 'bg-stone-100',
                    )}
                >
                    {line.quantity}
                    <span className="sr-only"> × </span>
                </b>
                {line.name}
            </p>
            <span
                className={cn(
                    'justify-self-end text-xs font-medium @sm/dishes:text-sm',
                    ready ? 'text-emerald-700' : 'text-stone-600',
                )}
            >
                {ready ? (
                    '✓ '
                ) : (
                    <span className="mr-1 inline-block size-2 rounded-full bg-orange-500" />
                )}
                {line.status}
            </span>
            {line.note && (
                <p className="col-span-full rounded-md border-l-3 border-amber-500 bg-[#fff1d9] px-2 py-1 text-sm font-medium whitespace-pre-wrap text-amber-900 @sm/dishes:ml-10">
                    <strong className="sr-only">Note: </strong>
                    {line.note}
                </p>
            )}
        </li>
    );
}

export type SheetPositions = {
    current: Map<string, { start: number; top: number }>;
};

function TicketCard({
    ticket,
    stack,
    elapsed,
    positions,
    anchor,
    onSheet,
}: {
    ticket: Ticket;
    stack?: Stack;
    elapsed: number;
    positions: SheetPositions;
    anchor: number;
    onSheet: (id: string, start: number) => void;
}) {
    const { lines } = ticket;
    const fresh = lines.every((line) => line.status === 'Pending');
    const bar = /\b(bar|barra)\b/i.test(ticket.station);
    const sheets = stack?.sheets ?? [
        { start: 0, split: lines.length, end: lines.length, scrollable: false },
    ];
    const current = Math.max(
        0,
        sheets.findIndex((sheet) => sheet.end > anchor),
    );
    const { start, split, end, scrollable } = sheets[current];
    const pane = useRef<HTMLDivElement>(null);
    useLayoutEffect(() => {
        const offsets = positions.current;
        const saved = offsets.get(ticket.id);
        offsets.delete(ticket.id);
        if (!scrollable) return;
        const element = pane.current!;
        if (saved?.start === start) element.scrollTop = saved.top;
        return () => {
            if (element.scrollTop)
                offsets.set(ticket.id, { start, top: element.scrollTop });
        };
    }, [positions, ticket.id, start, scrollable]);
    const firstTab = Math.max(0, Math.min(current - 1, sheets.length - 3));
    const notes = lines.filter(
        (line, i) => line.note && (i < start || i >= end),
    ).length;

    return (
        <article
            data-ticket={ticket.id}
            data-new={fresh || undefined}
            className={cn(
                '@container/card min-w-0 rounded-2xl border-2 bg-white text-stone-900 shadow-sm',
                stack?.wide && 'col-span-2',
                fresh && elapsed < 10000
                    ? 'border-orange-500'
                    : 'border-stone-200',
                fresh &&
                    'motion-safe:transition-colors motion-safe:duration-700',
            )}
        >
            <header
                className={cn(
                    'flex flex-wrap items-center justify-between gap-1 rounded-t-[14px] border-t-4 px-3 py-2 @sm/card:px-4 @sm/card:py-3',
                    bar
                        ? 'border-teal-700 bg-[#ddf4ee]'
                        : 'border-orange-700 bg-[#fff0da]',
                )}
            >
                <div className="min-w-0 flex-1 space-y-1">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <h3 className="text-lg leading-tight font-bold @sm/card:text-[23px]">
                            Table {ticket.table}
                            <span className="text-sm font-medium text-stone-700">
                                {' '}
                                · Round {ticket.round}
                            </span>
                        </h3>
                        {fresh && (
                            <span className="rounded-md border border-orange-300 bg-orange-100 px-2 text-xs leading-5 font-semibold text-orange-900">
                                New
                            </span>
                        )}
                    </div>
                    <p className="text-sm font-medium text-stone-700">
                        <span
                            className={cn(
                                'mr-2 inline-block size-2 rounded-full',
                                bar ? 'bg-teal-700' : 'bg-orange-700',
                            )}
                        />
                        {ticket.station} · #{ticket.order}
                    </p>
                </div>
                <span className="flex items-center gap-1 text-[22px] leading-none font-bold whitespace-nowrap text-slate-900 tabular-nums @sm/card:gap-2 @sm/card:text-[31px]">
                    <Clock3
                        aria-label="Elapsed time"
                        className="size-4 text-slate-600 @sm/card:size-[22px]"
                    />
                    {wait(elapsed)}
                </span>
            </header>
            {sheets.length > 1 && (
                <div
                    aria-live="polite"
                    className="flex min-h-10 items-center gap-2 bg-stone-100 px-2 text-xs font-medium tabular-nums @sm/card:px-4 @sm/card:text-sm"
                >
                    <b className="rounded-md bg-stone-800 px-2 py-1 text-white">
                        {current + 1}/{sheets.length}
                    </b>
                    Lines {start + 1}–{end}
                    <span className="ml-auto text-stone-600">
                        {lines.length} lines total
                    </span>
                </div>
            )}
            <div
                key={start}
                ref={pane}
                className={cn(
                    'grid auto-rows-max',
                    scrollable && 'overflow-y-auto overscroll-contain',
                    stack?.wide && 'grid-cols-2 gap-5',
                )}
                style={{ height: stack?.height }}
            >
                {/* Keep inactive lines measurable at their actual column width. */}
                {(stack?.wide ? [split, lines.length] : [lines.length]).map(
                    (until, col) => {
                        const from = col ? split : 0;
                        return (
                            <ul
                                key={col}
                                className="@container/dishes relative min-w-0 overflow-clip"
                            >
                                {lines.slice(from, until).map((line, index) => (
                                    <DishLine
                                        key={from + index}
                                        line={line}
                                        inactive={
                                            from + index < start ||
                                            from + index >= end
                                        }
                                    />
                                ))}
                            </ul>
                        );
                    },
                )}
            </div>
            {sheets.length > 1 && (
                <div className="mx-1 flex min-h-14 flex-wrap items-center gap-x-2 gap-y-1 rounded-b-xl border-t border-stone-300 bg-[#f4eadb] px-1 py-1 text-xs font-semibold shadow-[0_5px_0_-1px_#deccb2] @sm/card:px-3 @sm/card:text-sm">
                    <div className="flex basis-full flex-wrap justify-center gap-1 @min-[15rem]/card:basis-auto">
                        {sheets.map((sheet, i) => (
                            <button
                                key={sheet.start}
                                hidden={
                                    sheets.length > 3 &&
                                    (i < firstTab || i >= firstTab + 3)
                                }
                                type="button"
                                aria-label={`Sheet ${i + 1} of ${sheets.length}`}
                                aria-pressed={i === current}
                                onClick={() => onSheet(ticket.id, sheet.start)}
                                className="min-h-11 min-w-[44px] flex-1 cursor-pointer rounded-lg bg-white px-1 tabular-nums hover:bg-orange-100 focus-visible:outline-2 focus-visible:-outline-offset-2 aria-pressed:bg-stone-800 aria-pressed:text-white"
                            >
                                {i + 1}
                                {sheets.length <= 3 && `/${sheets.length}`}
                            </button>
                        ))}
                    </div>
                    <span className="ml-auto flex basis-full flex-wrap justify-end gap-x-2 @min-[15rem]/card:block @min-[15rem]/card:basis-auto">
                        +{lines.length - end + start} more
                        {notes > 0 && (
                            <span className="block text-amber-900">
                                {notes} {notes === 1 ? 'note' : 'notes'}
                            </span>
                        )}
                    </span>
                </div>
            )}
        </article>
    );
}

export type TicketLayout = { columns: number; stacks: Record<string, Stack> };

export default function TicketGrid({
    tickets,
    received,
    layout,
    setLayout,
    scroll,
    positions,
    anchors,
    onSheet,
}: {
    tickets: Ticket[];
    received: number;
    layout: TicketLayout;
    setLayout: (layout: TicketLayout) => void;
    scroll: { current: number };
    positions: SheetPositions;
    anchors: Record<string, number>;
    onSheet: (id: string, start: number) => void;
}) {
    const viewport = useRef<HTMLDivElement>(null);
    const restoring = useRef(true);
    const [edges, setEdges] = useState<{
        above: HTMLElement[];
        below: HTMLElement[];
    }>({ above: [], below: [] });
    const [now, setNow] = useState(received);
    useEffect(() => {
        const timer = window.setInterval(() => setNow(performance.now()), 500);
        return () => window.clearInterval(timer);
    }, []);
    useLayoutEffect(() => {
        const box = viewport.current!;
        const cards = Array.from(box.querySelectorAll('article'));
        function locate() {
            const { top, bottom } = box.getBoundingClientRect();
            const above: HTMLElement[] = [],
                below: HTMLElement[] = [];
            for (const card of cards) {
                if (!card.hasAttribute('data-new')) continue;
                const rect = card.getBoundingClientRect();
                if (rect.top >= bottom) below.push(card);
                else if (rect.bottom <= top) above.push(card);
            }
            setEdges({ above, below });
        }
        function measure() {
            const columns =
                getComputedStyle(box).gridTemplateColumns.split(' ').length;
            const stacks = layoutTickets(
                cards,
                columns,
                box.clientHeight - 36,
                columns === layout.columns ? layout.stacks : {},
            );
            if (
                JSON.stringify(stacks) !== JSON.stringify(layout.stacks) ||
                columns !== layout.columns
            )
                setLayout({ columns, stacks });
            else if (restoring.current) {
                box.scrollTop = scroll.current;
                restoring.current = false;
            }
            locate();
        }
        const observer = new ResizeObserver(measure);
        observer.observe(box);
        for (const card of cards) observer.observe(card);
        measure();
        box.addEventListener('scroll', locate);
        return () => {
            observer.disconnect();
            box.removeEventListener('scroll', locate);
        };
    }, [tickets, layout, scroll, setLayout]);

    return (
        <div className="relative min-h-0 flex-1">
            <div
                ref={viewport}
                onScroll={(event) => {
                    scroll.current = event.currentTarget.scrollTop;
                }}
                className="absolute inset-y-0 right-12 left-0 grid [scrollbar-gutter:stable] auto-rows-max grid-cols-[repeat(auto-fill,minmax(min(100%,max(21rem,(100%_-_3rem)/4)),1fr))] content-start items-start gap-4 overflow-y-auto overscroll-contain py-4 pr-1 pl-3 sm:pl-6"
            >
                {tickets.map((ticket) => (
                    <TicketCard
                        key={ticket.id}
                        ticket={ticket}
                        positions={positions}
                        anchor={anchors[ticket.id] ?? 0}
                        onSheet={onSheet}
                        stack={layout.stacks[ticket.id]}
                        elapsed={ticket.elapsedMs + Math.max(0, now - received)}
                    />
                ))}
            </div>
            {(['above', 'below'] as const).map((direction) => {
                const cards = edges[direction];
                const up = direction === 'above';
                return (
                    cards.length > 0 && (
                        <Button
                            key={direction}
                            className={cn(
                                'absolute right-1 h-auto w-11 flex-col gap-0 rounded-xl py-2 text-xs shadow-md has-[>svg]:px-0',
                                up ? 'top-4' : 'bottom-4 flex-col-reverse',
                            )}
                            aria-label={`${cards.length} new ${direction}`}
                            onClick={() =>
                                cards[up ? cards.length - 1 : 0].scrollIntoView(
                                    { block: 'center' },
                                )
                            }
                        >
                            {up ? <ArrowUp /> : <ArrowDown />}
                            <span className="leading-4">
                                <strong className="block text-base tabular-nums">
                                    {cards.length}
                                </strong>
                                new
                            </span>
                        </Button>
                    )
                );
            })}
        </div>
    );
}
