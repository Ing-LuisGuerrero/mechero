import { ArrowDown, ArrowUp, Clock3 } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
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

// Measure real lines, including wrapped notes, across all current parts.
function breaks(cards: HTMLElement[], height: number) {
    const header = cards[0]
        .querySelector('header')!
        .getBoundingClientRect().height;
    const ends: number[] = [];
    let used = 0,
        count = 0;
    for (const card of cards) {
        for (const line of card.querySelectorAll('li')) {
            const size = line.getBoundingClientRect().height;
            if (used && used + size + header > height) {
                ends.push(count);
                used = 0;
            }
            used += size;
            count++;
        }
    }
    return [...ends, count];
}

export default function TicketGrid({
    tickets,
    received,
}: {
    tickets: Ticket[];
    received: number;
}) {
    const viewport = useRef<HTMLDivElement>(null);
    const [showEdges, setShowEdges] = useState(false);
    const [parts, setParts] = useState<Record<string, number[]>>({});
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
        const groups = Map.groupBy(
            box.querySelectorAll<HTMLElement>('article'),
            (card) => card.dataset.ticket!,
        );
        function locate() {
            const { top, bottom } = box.getBoundingClientRect();
            const above: HTMLElement[] = [],
                below: HTMLElement[] = [];
            for (const cards of groups.values()) {
                if (!cards[0].hasAttribute('data-new')) continue;
                if (cards[0].getBoundingClientRect().top >= bottom)
                    below.push(cards[0]);
                else if (cards.at(-1)!.getBoundingClientRect().bottom <= top)
                    above.push(cards.at(-1)!);
            }
            setEdges({ above, below });
        }
        function measure() {
            // Keep both touch targets outside the cards without moving the queue on scroll.
            setShowEdges(
                groups.size > 1 &&
                    box.scrollHeight > box.parentElement!.clientHeight,
            );
            const next: Record<string, number[]> = {};
            for (const [id, cards] of groups)
                next[id] = breaks(cards, box.clientHeight - 36);
            if (JSON.stringify(next) !== JSON.stringify(parts)) setParts(next);
            locate();
        }
        const observer = new ResizeObserver(measure);
        observer.observe(box);
        for (const group of groups.values())
            for (const card of group) observer.observe(card);
        measure();
        box.addEventListener('scroll', locate);
        return () => {
            observer.disconnect();
            box.removeEventListener('scroll', locate);
        };
    }, [tickets, parts]);

    return (
        <div className="relative min-h-0 flex-1">
            <div
                ref={viewport}
                className={cn(
                    'absolute inset-x-0 grid [scrollbar-gutter:stable] auto-rows-max grid-cols-[repeat(auto-fill,minmax(min(100%,19rem),1fr))] content-start items-start gap-4 overflow-y-auto overscroll-contain px-3 py-4 sm:px-6',
                    showEdges ? 'inset-y-12' : 'inset-y-0',
                )}
            >
                {tickets.flatMap((ticket) => {
                    const fresh = ticket.lines.every(
                        (line) => line.status === 'Pending',
                    );
                    const elapsed =
                        ticket.elapsedMs + Math.max(0, now - received);
                    const ends = parts[ticket.id] ?? [ticket.lines.length];
                    return ends.map((end, index) => (
                        <article
                            key={`${ticket.id}:${index}`}
                            data-ticket={ticket.id}
                            data-new={fresh || undefined}
                            className={cn(
                                'overflow-hidden rounded-2xl border-2 bg-card shadow-xs',
                                fresh && elapsed < 10000
                                    ? 'border-orange-500'
                                    : 'border-zinc-200 dark:border-zinc-800',
                                fresh &&
                                    'motion-safe:transition-colors motion-safe:duration-700',
                            )}
                        >
                            <header className="space-y-1 bg-muted/60 px-4 py-3">
                                <div className="flex items-start justify-between gap-2">
                                    <h3 className="text-lg font-bold">
                                        Table {ticket.table} · Round{' '}
                                        {ticket.round}
                                    </h3>
                                    {fresh && (
                                        <span className="rounded-full bg-orange-100 px-2.5 py-1 text-xs font-semibold text-orange-900">
                                            New
                                        </span>
                                    )}
                                </div>
                                <div className="flex items-center justify-between gap-2 text-sm font-medium">
                                    <span>
                                        #{ticket.order} · {ticket.station}
                                    </span>
                                    <span className="flex shrink-0 items-center gap-1.5 tabular-nums">
                                        {ends.length > 1 &&
                                            `${index + 1}/${ends.length}`}
                                        <Clock3 className="size-4" />
                                        {wait(elapsed)}
                                    </span>
                                </div>
                            </header>
                            <ul>
                                {ticket.lines
                                    .slice(ends[index - 1] ?? 0, end)
                                    .map((line, i) => (
                                        <li
                                            key={i}
                                            className={cn(
                                                'space-y-1 border-t px-4 py-3',
                                                line.status === 'Ready' &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            <p className="text-lg font-semibold">
                                                {line.quantity} × {line.name}
                                            </p>
                                            {line.note && (
                                                <p className="rounded-lg bg-muted px-2 py-1.5 whitespace-pre-wrap">
                                                    <strong>Note:</strong>{' '}
                                                    {line.note}
                                                </p>
                                            )}
                                            <p className="text-sm text-muted-foreground">
                                                {line.status === 'Ready' &&
                                                    '✓ '}
                                                {line.status}
                                            </p>
                                        </li>
                                    ))}
                            </ul>
                        </article>
                    ));
                })}
            </div>
            {(['above', 'below'] as const).map((direction) => {
                const cards = edges[direction];
                const up = direction === 'above';
                return (
                    cards.length > 0 && (
                        <Button
                            key={direction}
                            className={cn(
                                'absolute left-1/2 h-11 -translate-x-1/2 rounded-full shadow-md',
                                up ? 'top-1' : 'bottom-1',
                            )}
                            aria-label={`${cards.length} new ${direction}`}
                            onClick={() =>
                                cards[up ? cards.length - 1 : 0].scrollIntoView(
                                    { block: 'center' },
                                )
                            }
                        >
                            {up ? <ArrowUp /> : <ArrowDown />}
                            {cards.length} new
                        </Button>
                    )
                );
            })}
        </div>
    );
}
