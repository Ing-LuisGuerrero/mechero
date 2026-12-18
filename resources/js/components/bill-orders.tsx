import { Minus, Plus, RefreshCw } from 'lucide-react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Product = {
    id: number;
    name: string;
    price: string;
    category: string;
    description?: string;
};
type Dish = { quantity: number; note: string | null };
type Line = Dish & {
    id: number;
    version: number;
    name: string;
    unit_price: string;
    amount: string;
    available: boolean;
    status: string | null;
    destination: string | null;
    inactive_area: string | null;
};
type Change = { line: number; version: number } & (
    | { action: 'remove' }
    | ({ action: 'edit' } & Dish)
);
type Operation =
    | Change
    | { action: 'view' }
    | { action: 'send'; review: string }
    | ({ action: 'add'; product: number } & Dish);
export type Orders = {
    canOrder: boolean;
    currency: string | null;
    menu: Product[];
    draft: Line[];
    review: string;
    total?: string;
    rounds?: { number: number; order: number; lines: Line[] }[];
    issue?: 'unavailable' | 'changed' | 'gone' | 'conflict';
    alreadySent?: number;
    sent?: number;
    warnings?: string[];
};
export type OrderRequest = (
    operation: Operation & { bill: number },
    signal: AbortSignal,
) => Promise<Orders>;

function Item({ line }: { line: Line }) {
    return (
        <div className="grid gap-1">
            <div className="flex flex-wrap justify-between gap-x-3 font-medium">
                <span>
                    {line.quantity} × {line.name}
                </span>
                <span>{line.amount}</span>
            </div>
            <p className="text-xs text-muted-foreground">
                {line.unit_price} each{' '}
                {line.status && (
                    <>
                        · {line.destination ?? 'Direct handoff'} ·{' '}
                        <strong
                            className={
                                line.status === 'Ready'
                                    ? 'text-green-700 dark:text-green-400'
                                    : ''
                            }
                        >
                            {line.status}
                        </strong>
                    </>
                )}
            </p>
            {line.note && <p className="whitespace-pre-wrap">{line.note}</p>}
            {line.inactive_area && (
                <p className="text-amber-700 dark:text-amber-400">
                    {line.inactive_area} is inactive. Sent to General
                    preparation.
                </p>
            )}
        </div>
    );
}

function DishFields({
    dish,
    change,
}: {
    dish: Dish;
    change: (dish: Dish) => void;
}) {
    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Label htmlFor="dish-quantity">Quantity</Label>
                <div className="flex gap-1">
                    <Button
                        type="button"
                        variant="outline"
                        aria-label="Decrease quantity"
                        disabled={dish.quantity <= 1}
                        onClick={() =>
                            change({ ...dish, quantity: dish.quantity - 1 })
                        }
                    >
                        <Minus />
                    </Button>
                    <Input
                        className="w-16 text-center"
                        id="dish-quantity"
                        inputMode="numeric"
                        required
                        value={dish.quantity || ''}
                        onChange={(event) => {
                            if (/^\d{0,4}$/.test(event.target.value))
                                change({
                                    ...dish,
                                    quantity: Number(event.target.value),
                                });
                        }}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        aria-label="Increase quantity"
                        disabled={dish.quantity >= 9999}
                        onClick={() =>
                            change({ ...dish, quantity: dish.quantity + 1 })
                        }
                    >
                        <Plus />
                    </Button>
                </div>
            </div>
            <Label htmlFor="dish-note">Note (optional)</Label>
            <textarea
                className="w-full rounded-md border bg-background p-2"
                id="dish-note"
                rows={2}
                maxLength={1000}
                value={dish.note ?? ''}
                onChange={(event) =>
                    change({ ...dish, note: event.target.value })
                }
            />
        </>
    );
}

export default function BillOrders({
    bill,
    request,
    setPending,
}: {
    bill: number;
    request: OrderRequest;
    setPending: (value: boolean) => void;
}) {
    const [orders, setOrders] = useState<Orders>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [product, setProduct] = useState<Product>();
    const [dish, setDish] = useState<Dish>({ quantity: 1, note: null });
    const [editing, setEditing] = useState<number>();
    const [conflict, setConflict] = useState<Change>();
    const [menu, setMenu] = useState(false);
    const [filter, setFilter] = useState('');
    const timer = useRef<number>(undefined);
    const heading = useRef<HTMLDivElement>(null);
    const running = useRef(false);
    const saved = orders?.draft.find((line) => line.id === conflict?.line);

    async function apply(operation: Operation) {
        if (running.current) return;
        running.current = true;
        setBusy(true);
        setPending(true);
        setError('');
        try {
            const next = await request(
                { bill, ...operation },
                AbortSignal.timeout(10000),
            );
            setOrders(next);
            if (next.issue || next.sent || next.alreadySent)
                requestAnimationFrame(() =>
                    heading.current?.scrollIntoView({ block: 'nearest' }),
                );
            if (next.issue === 'conflict' && 'line' in operation) {
                setConflict(operation);
            } else {
                setConflict(undefined);
            }
            if (operation.action !== 'edit' || next.issue || conflict)
                setEditing(undefined);
            setProduct(undefined);
            setMenu(false);
        } catch {
            setError(
                'Could not confirm the change. Refresh the bill before trying again.',
            );
        } finally {
            running.current = false;
            setBusy(false);
            setPending(false);
        }
    }
    const load = useEffectEvent(() => void apply({ action: 'view' }));
    useEffect(() => {
        load();
        return () => {
            window.clearTimeout(timer.current);
            setPending(false);
        };
    }, [bill, setPending]);

    function edit(line: Line, next: Dish) {
        window.clearTimeout(timer.current);
        setDish(next);
        const changed =
            next.quantity !== line.quantity ||
            (next.note?.trim() || null) !== line.note;
        setPending(changed && !!next.quantity);
        if (!changed || !next.quantity) return;
        timer.current = window.setTimeout(
            () =>
                void apply({
                    action: 'edit',
                    line: line.id,
                    version: line.version,
                    quantity: next.quantity,
                    note: next.note,
                }),
            500,
        );
    }

    if (error)
        return (
            <div role="alert" className="grid gap-2 text-sm">
                {error}
                <Button onClick={() => void apply({ action: 'view' })}>
                    Refresh bill
                </Button>
            </div>
        );
    if (!orders) return <p role="status">Loading items…</p>;
    const products = orders.menu.filter((p) =>
        `${p.name} ${p.category}`
            .toLowerCase()
            .includes(filter.trim().toLowerCase()),
    );
    const notice = orders.alreadySent
        ? `Round ${orders.alreadySent} was already sent.`
        : orders.sent
          ? `Round ${orders.sent} sent.`
          : orders.issue === 'changed'
            ? 'The round changed on another device. Review the updated items and send again.'
            : orders.issue === 'gone'
              ? 'This item was removed or sent on another device.'
              : orders.issue === 'unavailable'
                ? 'An item is unavailable. Nothing was submitted.'
                : '';
    return (
        <fieldset
            disabled={busy}
            className="grid min-w-0 gap-3 border-t pt-3 text-sm wrap-anywhere tabular-nums"
        >
            <div
                ref={heading}
                className="flex flex-wrap items-center justify-between gap-2"
            >
                {orders.total !== undefined && (
                    <strong className="text-base">
                        Confirmed total · {orders.currency} {orders.total}
                    </strong>
                )}
                {!editing && !conflict && !menu && (
                    <Button
                        aria-label="Refresh bill"
                        variant="ghost"
                        onClick={() => void apply({ action: 'view' })}
                    >
                        <RefreshCw />
                    </Button>
                )}
            </div>
            {busy && (
                <p role="status">{editing ? 'Saving…' : 'Updating bill…'}</p>
            )}
            {notice && (
                <p
                    role="status"
                    className="rounded-lg bg-orange-50 p-3 text-orange-950"
                >
                    {notice}
                    {!orders.rounds && orders.warnings?.join(' ')}
                </p>
            )}
            {conflict && saved ? (
                <div
                    role="alert"
                    className="grid gap-2 rounded-xl border border-amber-500 p-3"
                >
                    <strong>{saved.name} changed on another device</strong>
                    <p>
                        Saved: {saved.quantity} · {saved.note || 'No note'}
                    </p>
                    <p>
                        Proposed:{' '}
                        {conflict.action === 'remove'
                            ? 'Remove item'
                            : `${conflict.quantity} · ${conflict.note || 'No note'}`}
                    </p>
                    <Button
                        variant="outline"
                        onClick={() => setConflict(undefined)}
                    >
                        Keep saved
                    </Button>
                    <Button
                        onClick={() =>
                            void apply({ ...conflict, version: saved.version })
                        }
                    >
                        Use proposed change
                    </Button>
                </div>
            ) : menu ? (
                product ? (
                    <form
                        className="grid gap-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (dish.quantity)
                                void apply({
                                    action: 'add',
                                    product: product.id,
                                    ...dish,
                                });
                        }}
                    >
                        <strong>
                            {product.name} · {orders.currency} {product.price}
                        </strong>
                        {product.description && <p>{product.description}</p>}
                        <DishFields dish={dish} change={setDish} />
                        <Button disabled={!dish.quantity}>Add to unsent</Button>
                        <Button
                            variant="outline"
                            type="button"
                            onClick={() => setProduct(undefined)}
                        >
                            Back to menu
                        </Button>
                    </form>
                ) : (
                    <>
                        <Input
                            aria-label="Search menu"
                            placeholder="Search products or categories"
                            value={filter}
                            onChange={(event) => setFilter(event.target.value)}
                        />
                        <div className="grid max-h-[35dvh] gap-2 overflow-auto">
                            {!products.length && (
                                <p>
                                    {orders.menu.length
                                        ? 'No matching products.'
                                        : 'No published products.'}
                                </p>
                            )}
                            {products.map((p) => (
                                <button
                                    key={p.id}
                                    className="flex items-center justify-between gap-2 rounded-xl border p-3 text-left hover:border-orange-500"
                                    onClick={() => {
                                        setDish({ quantity: 1, note: null });
                                        setProduct(p);
                                    }}
                                >
                                    <span>
                                        <small className="block text-muted-foreground">
                                            {p.category}
                                        </small>
                                        {p.name}
                                    </span>
                                    <span>{p.price}</span>
                                </button>
                            ))}
                        </div>
                        <Button
                            variant="outline"
                            onClick={() => setMenu(false)}
                        >
                            Back to bill
                        </Button>
                    </>
                )
            ) : (
                <>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="font-semibold">
                            Unsent · {orders.draft.length}
                        </h3>
                        {orders.canOrder && !editing && (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setFilter('');
                                    setMenu(true);
                                }}
                            >
                                <Plus />
                                Add item
                            </Button>
                        )}
                    </div>
                    {orders.draft.map((line) => (
                        <div
                            key={line.id}
                            className="grid gap-2 rounded-xl border p-3"
                        >
                            <Item line={line} />
                            {orders.canOrder && !line.available && (
                                <p className="text-red-600">Unavailable</p>
                            )}
                            {editing === line.id ? (
                                <>
                                    <DishFields
                                        dish={dish}
                                        change={(next) => edit(line, next)}
                                    />
                                    <Button
                                        variant="outline"
                                        disabled={
                                            dish.quantity !== line.quantity ||
                                            (dish.note?.trim() || null) !==
                                                line.note
                                        }
                                        onClick={() => setEditing(undefined)}
                                    >
                                        Done
                                    </Button>
                                </>
                            ) : (
                                orders.canOrder &&
                                !editing && (
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            variant="secondary"
                                            onClick={() => {
                                                setEditing(line.id);
                                                setDish({
                                                    quantity: line.quantity,
                                                    note: line.note,
                                                });
                                            }}
                                        >
                                            Edit item
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            onClick={() =>
                                                void apply({
                                                    action: 'remove',
                                                    line: line.id,
                                                    version: line.version,
                                                })
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                )
                            )}
                        </div>
                    ))}
                    {orders.canOrder && !editing && orders.draft.length > 0 && (
                        <Button
                            className="h-11 bg-orange-700 text-white hover:bg-orange-800"
                            disabled={orders.draft.some(
                                (line) => !line.available,
                            )}
                            onClick={() =>
                                void apply({
                                    action: 'send',
                                    review: orders.review,
                                })
                            }
                        >
                            Send to preparation
                        </Button>
                    )}
                    {orders.rounds?.map((round) => (
                        <section
                            key={round.number}
                            className="grid gap-3 border-t pt-3"
                        >
                            <h3 className="font-semibold">
                                Round {round.number} · #{round.order}
                            </h3>
                            {round.lines.map((line) => (
                                <Item key={line.id} line={line} />
                            ))}
                        </section>
                    ))}
                </>
            )}
        </fieldset>
    );
}
