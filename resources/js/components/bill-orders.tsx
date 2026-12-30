import {
    ArrowLeft,
    ReceiptText,
    ChevronDown,
    ChevronRight,
    CircleX,
    Minus,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Trash2,
} from 'lucide-react';
import {
    useEffect,
    useEffectEvent,
    useLayoutEffect,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import HoldButton from '@/components/hold-button';
import ServiceDrawer from '@/components/service-drawer';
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
import { randomUuid } from '@/lib/uuid';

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
    product_id: number;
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
const cancellationReasons = [
    ['opened-by-mistake', 'Opened by mistake'],
    ['guests-left-before-ordering', 'Guests left before ordering'],
    ['duplicate-seating', 'Duplicate seating'],
    ['other', 'Other'],
] as const;
type CancellationReason = (typeof cancellationReasons)[number][0];
type Cancellation = {
    action: 'cancel';
    review: string;
    reason: CancellationReason;
    note: string | null;
};
type Operation =
    | Change
    | Cancellation
    | { action: 'view' }
    | {
          action: 'send' | 'discard' | 'request-payment' | 'resume-ordering';
          review: string;
      }
    | ({ action: 'add'; product: number } & Dish);
type TicketOperation = Operation | { action: 'review-bill' };
type Visit = {
    canOrder: boolean;
    seatingVersion: number;
    guests: number;
    awaitingPayment: boolean;
};
type Orders = Visit & {
    tableName: string;
    checkoutReview?: string | null;
    cancellationReview?: string;
    currency: string | null;
    menu: Product[];
    draft: Line[];
    review: string;
    total?: string;
    rounds?: { number: number; order: number; lines: Line[] }[];
};
type Receipt = {
    issue?: 'unavailable' | 'changed' | 'gone' | 'conflict' | 'bill-changed';
    alreadySent?: number;
    sent?: number;
    warnings?: string[];
};
export type OrderResult = (Orders & Receipt) | { cancelled: true };
export type OrderRequest = (
    operation: Operation & { bill: number; operation?: string },
    signal: AbortSignal,
    automaticRetry: boolean,
) => Promise<OrderResult>;
type RunningRequest = { controller: AbortController; canRetry: boolean };

function matchesVisit(ticket: Visit, visit: Visit) {
    // A single guest correction leaves the draft and checkout state alone.
    // A gap can hide a complete request/resume cycle, even at the same total.
    return (
        ticket.awaitingPayment === visit.awaitingPayment &&
        (ticket.seatingVersion === visit.seatingVersion ||
            (ticket.seatingVersion + 1 === visit.seatingVersion &&
                ticket.guests !== visit.guests))
    );
}

async function requestWithRetries(
    request: OrderRequest,
    payload: Parameters<OrderRequest>[0],
    running: RunningRequest,
    reconnect: () => void,
    automatic: boolean,
) {
    // A poll can remove the ticket before the cancellation receipt arrives.
    // Give that single attempt its own deadline; only its receipt confirms success.
    if (payload.action === 'cancel')
        return request(payload, AbortSignal.timeout(10000), false);
    const { signal } = running.controller;
    const delays = [500, 1500];
    for (let attempt = 0; ; attempt++) {
        signal.throwIfAborted();
        try {
            return await request(
                payload,
                AbortSignal.any([signal, AbortSignal.timeout(10000)]),
                automatic || attempt > 0,
            );
        } catch (error) {
            const transient =
                error instanceof TypeError ||
                error instanceof SyntaxError ||
                (error instanceof DOMException &&
                    error.name === 'TimeoutError') ||
                (error instanceof Response && error.status >= 500);
            if (
                !transient ||
                payload.action === 'view' ||
                attempt >= delays.length ||
                !running.canRetry ||
                signal.aborted
            )
                throw error;
            reconnect();
            await new Promise((resolve) =>
                window.setTimeout(resolve, delays[attempt]),
            );
            if (!running.canRetry) throw error;
        }
    }
}

const primary =
    'min-h-12 h-auto rounded-2xl bg-orange-700 font-semibold text-white hover:bg-orange-800 whitespace-normal';
const icon = 'size-11 rounded-full';

// All prices on the ticket use the currency's published decimal scale.
function subtotal(items: { unit_price: string; quantity: number }[]) {
    const scale = Math.max(
        ...items.map((item) => item.unit_price.split('.')[1]?.length ?? 0),
    );
    const units = items.reduce((sum, line) => {
        const [whole, fraction = ''] = line.unit_price.split('.');
        return (
            sum +
            BigInt(whole + fraction.padEnd(scale, '0')) * BigInt(line.quantity)
        );
    }, 0n);
    const digits = units.toString().padStart(scale + 1, '0');
    return scale
        ? `${digits.slice(0, -scale)}.${digits.slice(-scale)}`
        : digits;
}

type Filters = { category: string; search: string };

function Catalog({
    orders,
    hidden,
    filters: { category, search },
    setFilters,
    pick,
    quick,
    disabled,
}: {
    orders: Orders;
    hidden: boolean;
    filters: Filters;
    setFilters: (filters: Filters) => void;
    pick: (product: Product) => void;
    quick: (product: Product) => void;
    disabled: boolean;
}) {
    const categories = [...new Set(orders.menu.map((p) => p.category))].sort();
    const active =
        category && categories.includes(category) ? category : undefined;
    const products = orders.menu.filter(
        (p) =>
            (!active || active === p.category) &&
            `${p.name} ${p.category}`
                .toLowerCase()
                .includes(search.trim().toLowerCase()),
    );
    const quantities = new Map<number, number>();
    for (const line of orders.draft)
        quantities.set(
            line.product_id,
            (quantities.get(line.product_id) ?? 0) + line.quantity,
        );
    return (
        <section
            data-catalog
            hidden={hidden}
            aria-label="Menu"
            className="min-h-0 min-w-0 flex-1 overflow-auto overscroll-contain px-3 pb-3 md:px-5"
        >
            <div className="sticky top-0 z-10 flex items-center gap-2 bg-white pb-2 dark:bg-zinc-900">
                <div className="relative min-w-0 flex-1">
                    <Search className="absolute top-3 left-3 size-5 text-zinc-500" />
                    <Input
                        type="search"
                        className="h-11 rounded-full bg-white pl-10 dark:bg-zinc-900"
                        aria-label="Search menu"
                        placeholder="Search menu"
                        value={search}
                        onChange={(e) => {
                            setFilters({ category, search: e.target.value });
                            e.currentTarget.closest('section')?.scrollTo(0, 0);
                        }}
                    />
                </div>
                <div className="relative w-[38%] max-w-52">
                    <select
                        aria-label="Category"
                        value={active ?? ''}
                        onChange={(e) => {
                            setFilters({ category: e.target.value, search });
                            e.currentTarget.closest('section')?.scrollTo(0, 0);
                        }}
                        className="h-11 w-full appearance-none truncate rounded-full border bg-background pr-7 pl-3 text-sm font-medium"
                    >
                        <option value="">All items</option>
                        {categories.map((c) => (
                            <option key={c}>{c}</option>
                        ))}
                    </select>
                    <ChevronDown className="pointer-events-none absolute top-3.5 right-3 size-4" />
                </div>
            </div>
            <fieldset
                disabled={disabled}
                className="grid min-w-0 grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4 lg:gap-3"
            >
                {!products.length && (
                    <p className="col-span-full text-muted-foreground">
                        {orders.menu.length
                            ? 'No matching products.'
                            : 'No published products.'}
                    </p>
                )}
                {products.map((p) => {
                    const count = quantities.get(p.id);
                    return (
                        <article
                            key={p.id}
                            className={cn(
                                'relative rounded-[20px] border border-zinc-200 bg-white shadow-xs hover:border-orange-400 dark:border-zinc-700 dark:bg-zinc-900',
                                count &&
                                    'border-orange-600 ring-1 ring-orange-600',
                            )}
                        >
                            <button
                                className="flex min-h-28 w-full flex-col items-start gap-1 rounded-[20px] p-2.5 text-left wrap-anywhere sm:min-h-32 sm:p-4"
                                onClick={() => pick(p)}
                            >
                                <span className="flex w-full items-start justify-between gap-1 text-xs font-medium">
                                    <span
                                        className={cn(
                                            'rounded-full px-2.5 py-1',
                                            [
                                                'bg-sky-50 text-sky-900',
                                                'bg-emerald-50 text-emerald-900',
                                                'bg-violet-50 text-violet-900',
                                                'bg-amber-50 text-amber-900',
                                            ][
                                                categories.indexOf(p.category) %
                                                    4
                                            ],
                                        )}
                                    >
                                        {p.category}
                                    </span>
                                    {count && (
                                        <span className="rounded-full bg-orange-700 px-2 py-0.5 text-white">
                                            {count}
                                        </span>
                                    )}
                                </span>
                                <strong className="grow text-base leading-tight tracking-tight sm:text-xl">
                                    {p.name}
                                </strong>
                                <span className="flex min-h-10 items-center pr-9 text-sm font-medium tabular-nums sm:text-base">
                                    {p.price}
                                </span>
                            </button>
                            <Button
                                variant="ghost"
                                className="absolute right-2 bottom-2 size-11 rounded-full bg-orange-50 text-orange-800 hover:bg-orange-700 hover:text-white sm:right-4 sm:bottom-4"
                                aria-label={`Quick add ${p.name}`}
                                onClick={() => quick(p)}
                            >
                                <Plus className="size-5" />
                            </Button>
                        </article>
                    );
                })}
            </fieldset>
        </section>
    );
}

function DishDetail({
    table,
    dish,
    savedNote,
    review,
    retry,
    failedEdit,
    reconnecting,
    setDish,
    product,
    line,
    currency,
    busy,
    close,
    apply,
}: {
    table: string;
    dish: Dish;
    savedNote?: string | null;
    review?: () => void;
    retry?: () => void;
    failedEdit?: Dish;
    reconnecting: boolean;
    setDish: (dish: Dish) => void;
    product?: Product;
    line?: Line;
    currency: string | null;
    busy: boolean;
    close: () => void;
    apply: (operation: Operation) => void;
}) {
    const price = line?.unit_price ?? product!.price;
    const adding = (busy || !!retry) && !line;
    const newerDraft =
        failedEdit &&
        (dish.quantity !== failedEdit.quantity ||
            dish.note !== failedEdit.note);
    const changed =
        line &&
        !retry &&
        !review &&
        (dish.quantity !== line.quantity ||
            (dish.note !== savedNote &&
                (dish.note?.trim() || null) !== line.note));
    const pending = changed && !!dish.quantity && !busy;
    function save() {
        if (line && pending)
            apply({
                action: 'edit',
                line: line.id,
                version: line.version,
                ...dish,
            });
    }
    const autosave = useEffectEvent(save);
    useEffect(() => {
        if (!pending) return;
        const timer = window.setTimeout(autosave, 500);
        return () => window.clearTimeout(timer);
    }, [pending, dish]);
    const saving = busy || changed;
    function actionLabel() {
        if (reconnecting) return 'Reconnecting…';
        if (retry) return 'Retry';
        if (review) return 'Review changes';
        if (!line) return adding ? 'Adding…' : 'Add to unsent';
        return saving && dish.quantity ? 'Saving…' : 'Done';
    }
    const blocked =
        !dish.quantity && (line || dish.note?.trim())
            ? 'Enter a quantity'
            : review
              ? 'Review changes'
              : saving
                ? 'Saving…'
                : newerDraft
                  ? 'Retry to save changes'
                  : undefined;
    const [compact, setCompact] = useState(true);
    const [noteOpen, setNoteOpen] = useState(false);
    const sheet = useRef<HTMLDivElement>(null);
    function dismiss() {
        const el = sheet.current;
        if (blocked || !el || el.inert) return;
        if (
            !window.matchMedia(
                '(width < 64rem) and (prefers-reduced-motion: no-preference)',
            ).matches
        )
            return close();
        el.inert = true;
        el.animate(
            [
                { transform: getComputedStyle(el).transform },
                { transform: 'translateY(100%)' },
            ],
            { duration: 230, easing: 'ease-in', fill: 'forwards' },
        ).onfinish = close;
    }
    return (
        <ServiceDrawer
            label="product"
            ref={sheet}
            compact={compact}
            toggle={() => setCompact(!compact)}
            disabled={adding}
            closeDisabled={(busy && !line) || !!newerDraft}
            dismiss={dismiss}
            blocked={blocked}
        >
            <div className="grid min-h-0 grow content-start overflow-y-auto overscroll-contain lg:grid-cols-[40%_1fr]">
                <div className="space-y-1 px-5 lg:min-h-64 lg:space-y-3 lg:bg-orange-50 lg:p-8 lg:dark:bg-orange-950/40">
                    <p className="text-sm font-medium text-muted-foreground lg:text-orange-800 lg:dark:text-orange-300">
                        <span className="lg:hidden">Table {table} · </span>
                        {product?.category ?? 'Unsent'}
                    </p>
                    <DialogTitle className="text-2xl font-bold tracking-tight lg:text-3xl">
                        {line?.name ?? product?.name}
                    </DialogTitle>
                    {product?.description && (
                        <p
                            className={cn(
                                'text-sm',
                                compact && 'max-lg:hidden',
                            )}
                        >
                            {product.description}
                        </p>
                    )}
                    <p className="font-semibold tabular-nums">
                        {currency} {price} each
                    </p>
                </div>
                {compact && (
                    <button
                        disabled={adding}
                        className="mx-5 flex min-h-11 min-w-0 items-center gap-2 text-sm font-semibold text-orange-700 lg:hidden dark:text-orange-300"
                        onClick={() => {
                            setCompact(false);
                            setNoteOpen(true);
                        }}
                    >
                        <Pencil className="size-4 shrink-0" />
                        <span className="truncate">
                            {dish.note?.trim() || 'Add note'}
                        </span>
                        <ChevronRight className="size-4 shrink-0" />
                    </button>
                )}
                <div
                    className={cn(
                        'max-lg:m-5 max-lg:rounded-2xl max-lg:border lg:space-y-4 lg:p-8',
                        compact && 'max-lg:hidden',
                        noteOpen && 'max-lg:border-orange-400',
                    )}
                >
                    <DialogDescription className="pr-8 max-lg:sr-only">
                        {line ? 'Edit item' : 'Add item'} · Table {table}
                    </DialogDescription>
                    <button
                        className="flex min-h-14 w-full items-center justify-between gap-3 px-4 text-left lg:hidden"
                        aria-expanded={noteOpen}
                        disabled={adding}
                        aria-controls="dish-note"
                        onClick={() => setNoteOpen(!noteOpen)}
                    >
                        <span className="min-w-0 font-semibold">
                            Note
                            {!noteOpen && (
                                <span className="block truncate text-sm font-normal text-muted-foreground">
                                    {dish.note?.trim() || 'Optional'}
                                </span>
                            )}
                        </span>
                        {noteOpen ? (
                            <Minus className="size-5 shrink-0 text-orange-700" />
                        ) : (
                            <Plus className="size-5 shrink-0" />
                        )}
                    </button>
                    <Label
                        htmlFor="dish-note"
                        className="text-base font-semibold max-lg:sr-only"
                    >
                        Note (optional)
                    </Label>
                    <textarea
                        id="dish-note"
                        disabled={adding}
                        onBlur={save}
                        placeholder="e.g. No onion"
                        rows={4}
                        className={cn(
                            'w-full rounded-2xl border bg-transparent p-3 text-base focus-visible:outline-orange-600 max-lg:mx-3 max-lg:mb-3 max-lg:w-[calc(100%-1.5rem)] max-lg:resize-none max-lg:bg-zinc-50 max-lg:dark:bg-zinc-800',
                            !noteOpen && 'max-lg:hidden',
                        )}
                        maxLength={1000}
                        value={dish.note ?? ''}
                        onChange={(e) =>
                            setDish({ ...dish, note: e.target.value })
                        }
                    />
                </div>
            </div>
            <footer className="flex shrink-0 flex-wrap items-center justify-between gap-3 border-t p-4 max-lg:pb-[max(1rem,env(safe-area-inset-bottom))] lg:p-6">
                {(review || retry) && (
                    <p
                        role="alert"
                        className="w-full text-sm font-medium text-amber-800 dark:text-amber-300"
                    >
                        {newerDraft
                            ? 'Retry to confirm the previous save and apply your latest changes.'
                            : retry
                              ? 'Could not confirm the save. You can safely retry.'
                              : 'This item changed on another device. Review before saving.'}
                    </p>
                )}
                {!dish.quantity && (
                    <p
                        id="quantity-error"
                        role="alert"
                        className="w-full text-sm font-medium text-destructive"
                    >
                        Enter a quantity from 1 to 9999.
                    </p>
                )}
                <div className="flex items-center justify-between rounded-full max-lg:bg-zinc-100 max-sm:w-full lg:border max-lg:dark:bg-zinc-800">
                    <Button
                        variant="ghost"
                        className={icon}
                        aria-label="Decrease quantity"
                        disabled={adding || dish.quantity <= 1}
                        onClick={() =>
                            setDish({
                                ...dish,
                                quantity: dish.quantity - 1,
                            })
                        }
                    >
                        <Minus />
                    </Button>
                    <Input
                        aria-label="Quantity"
                        disabled={adding}
                        onBlur={save}
                        aria-invalid={!dish.quantity}
                        aria-describedby={
                            !dish.quantity ? 'quantity-error' : undefined
                        }
                        className="h-11 w-16 border-0 bg-transparent text-center font-semibold shadow-none"
                        inputMode="numeric"
                        value={dish.quantity || ''}
                        onChange={(e) => {
                            if (/^\d{0,4}$/.test(e.target.value))
                                setDish({
                                    ...dish,
                                    quantity: Number(e.target.value),
                                });
                        }}
                    />
                    <Button
                        variant="ghost"
                        className={icon}
                        aria-label="Increase quantity"
                        disabled={adding || dish.quantity >= 9999}
                        onClick={() =>
                            setDish({
                                ...dish,
                                quantity: dish.quantity + 1,
                            })
                        }
                    >
                        <Plus />
                    </Button>
                </div>
                <Button
                    className={cn(
                        primary,
                        'grow basis-52 max-lg:rounded-full lg:max-w-80',
                    )}
                    disabled={saving || (!retry && !dish.quantity)}
                    onClick={
                        retry ??
                        review ??
                        (() =>
                            line
                                ? dismiss()
                                : apply({
                                      action: 'add',
                                      product: product!.id,
                                      ...dish,
                                  }))
                    }
                >
                    {actionLabel()}
                    {!review &&
                        !retry &&
                        !reconnecting &&
                        dish.quantity > 0 &&
                        ` · ${subtotal([{ unit_price: price, quantity: dish.quantity }])}`}
                </Button>
            </footer>
        </ServiceDrawer>
    );
}

function Item({ line, edit }: { line: Line; edit?: () => void }) {
    const name = `${line.quantity} × ${line.name}`;
    return (
        <div className="space-y-1">
            <div className="flex items-baseline justify-between gap-3 font-semibold">
                {edit ? (
                    <button
                        className="text-left underline decoration-dotted underline-offset-4 hover:text-orange-700"
                        aria-label={`Edit ${line.name}`}
                        onClick={edit}
                    >
                        {name}
                    </button>
                ) : (
                    <span>{name}</span>
                )}
                <span>{line.amount}</span>
            </div>
            <p className="text-xs text-muted-foreground">
                {line.unit_price} each{' '}
                {line.status && (
                    <>
                        {' '}
                        · {line.destination ?? 'Direct handoff'} ·{' '}
                        <strong
                            className={
                                line.status === 'Ready'
                                    ? 'text-emerald-700 dark:text-emerald-400'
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

function DraftItem({
    item,
    canOrder,
    edit,
    apply,
}: {
    item: Line;
    canOrder: boolean;
    edit?: () => void;
    apply: (change: Change) => void;
}) {
    const change = { line: item.id, version: item.version };
    function adjust(quantity: number) {
        apply({ action: 'edit', ...change, quantity, note: item.note });
    }
    return (
        <div className="space-y-2 border-b border-dashed pb-3">
            <Item line={item} edit={edit} />
            {canOrder && !item.available && (
                <p className="text-red-600">Unavailable</p>
            )}
            {edit && (
                <div className="flex items-center gap-2">
                    <Button
                        variant="outline"
                        className={icon}
                        disabled={item.quantity === 1}
                        aria-label={`Decrease ${item.name}`}
                        onClick={() => adjust(item.quantity - 1)}
                    >
                        <Minus />
                    </Button>
                    <span className="min-w-6 text-center font-semibold">
                        {item.quantity}
                    </span>
                    <Button
                        variant="outline"
                        className={icon}
                        disabled={item.quantity >= 9999}
                        aria-label={`Increase ${item.name}`}
                        onClick={() => adjust(item.quantity + 1)}
                    >
                        <Plus />
                    </Button>
                    <Button
                        variant="ghost"
                        className={cn(icon, 'ml-auto')}
                        aria-label={`Remove ${item.name}`}
                        onClick={() => apply({ action: 'remove', ...change })}
                    >
                        <Trash2 />
                    </Button>
                </div>
            )}
        </div>
    );
}

// Start each replacement set of actions disabled, even when a floor update
// remounts the ticket. A repeated tap must not activate the new control.
function GuardedActions({
    children,
    guarded,
    busy = false,
    className,
}: {
    children: ReactNode;
    guarded: boolean;
    busy?: boolean;
    className: string;
}) {
    const [settling, setSettling] = useState(guarded);
    const pressed = useRef<HTMLButtonElement | null>(null);
    useEffect(() => {
        if (!settling) return;
        const timer = window.setTimeout(() => setSettling(false), 500);
        return () => window.clearTimeout(timer);
    }, [settling]);
    return (
        <fieldset
            className={className}
            disabled={busy || settling}
            onPointerDownCapture={(event) => {
                pressed.current = (event.target as Element).closest(
                    'button:enabled',
                );
            }}
            onPointerCancelCapture={() => {
                pressed.current = null;
            }}
            onClickCapture={(event) => {
                // Touch release can synthesize a click on a replacement after a floor refresh.
                const button = (event.target as Element).closest('button');
                const startedHere = pressed.current === button;
                pressed.current = null;
                if (event.detail && button && !startedHere) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            }}
        >
            {children}
        </fieldset>
    );
}

function CheckoutActions({
    orders,
    review,
    checkout,
    apply,
    onReview,
}: {
    orders: Orders;
    review: string;
    checkout: boolean;
    apply: (operation: Operation) => void;
    onReview: (active: boolean) => void;
}) {
    if (orders.awaitingPayment)
        return (
            <Button
                className={primary}
                onClick={() => apply({ action: 'resume-ordering', review })}
            >
                Resume ordering
            </Button>
        );
    if (!checkout)
        return (
            <Button
                variant={orders.draft.length ? 'outline' : 'default'}
                className={orders.draft.length ? 'h-12 rounded-2xl' : primary}
                onClick={() => onReview(true)}
            >
                <ReceiptText /> Guest requested bill
            </Button>
        );
    return (
        <>
            {!orders.draft.length ? (
                <HoldButton
                    className={primary}
                    onConfirm={() =>
                        apply({ action: 'request-payment', review })
                    }
                >
                    Confirm bill request
                </HoldButton>
            ) : (
                orders.canOrder && (
                    <HoldButton
                        variant="outline"
                        duration={1200}
                        className="h-12 rounded-2xl text-red-800 hover:text-red-900 dark:text-red-300 dark:hover:text-red-200"
                        onConfirm={() => apply({ action: 'discard', review })}
                    >
                        <Trash2 /> Discard unsent items
                    </HoldButton>
                )
            )}
            <Button
                variant="ghost"
                className="h-11 rounded-2xl"
                onClick={() => onReview(false)}
            >
                Back to order
            </Button>
        </>
    );
}

function CancellationReview({
    draft,
    rejected,
    busy,
    confirm,
    back,
    children,
}: {
    draft: Line[];
    rejected?: Cancellation;
    busy: boolean;
    confirm: (reason: CancellationReason, note: string | null) => void;
    back: () => void;
    children: ReactNode;
}) {
    const [reason, setReason] = useState<CancellationReason>();
    const [note, setNote] = useState('');
    const other = reason === 'other';
    const explanation = other ? note.trim() : null;
    // Match BillCancellationReason::acceptsNote, including braille and musical blanks.
    const unsupported = other && note.includes('\0');
    const blank =
        other &&
        !/[^\s\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}\u2800\u{1D159}]/u.test(
            note,
        );
    const error =
        rejected && rejected.reason === reason && rejected.note === explanation
            ? 'Check the cancellation reason and note, then try again.'
            : unsupported
              ? 'This note contains an unsupported character. Retype it to continue.'
              : blank && note
                ? 'Enter a note with visible text.'
                : '';
    const noteInput = useRef<HTMLInputElement>(null);
    useLayoutEffect(() => {
        // The error expands the fixed actions below the scrollable review.
        if (error) noteInput.current?.scrollIntoView({ block: 'nearest' });
    }, [error]);
    return (
        <>
            <div className="min-h-0 grow space-y-4 overflow-y-auto overscroll-contain border-t py-3">
                <div className="space-y-1">
                    <h3 className="text-lg font-bold">Cancel bill?</h3>
                    <div className="space-y-1 text-muted-foreground">
                        {children}
                    </div>
                </div>
                <p className="rounded-2xl bg-amber-50 p-3 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
                    This ends the visit without taking payment. Only active
                    tables become available again.
                </p>
                {draft.length > 0 && (
                    <section className="space-y-3">
                        <h4 className="font-semibold text-red-800 dark:text-red-300">
                            Unsent items to discard · {draft.length}
                        </h4>
                        {draft.map((line) => (
                            <Item key={line.id} line={line} />
                        ))}
                    </section>
                )}
                <fieldset
                    disabled={busy}
                    className="grid min-w-0 gap-1.5 sm:grid-cols-2"
                >
                    <legend className="mb-2 font-semibold">
                        Reason for cancellation
                    </legend>
                    {cancellationReasons.map(([value, label]) => (
                        <label
                            key={value}
                            className="flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 has-checked:border-orange-600 has-checked:bg-orange-50 dark:has-checked:bg-orange-950"
                        >
                            <input
                                type="radio"
                                name="reason"
                                value={value}
                                required
                                checked={reason === value}
                                onChange={() => setReason(value)}
                                className="size-4 shrink-0 accent-orange-700"
                            />
                            {label}
                        </label>
                    ))}
                </fieldset>
                {other && (
                    <div className="grid gap-2">
                        <Label htmlFor="cancellation-note">
                            Note (required)
                        </Label>
                        <Input
                            ref={noteInput}
                            id="cancellation-note"
                            className="h-11 scroll-mb-3 rounded-xl focus-visible:ring-inset"
                            value={note}
                            required
                            maxLength={1000}
                            aria-invalid={!!error}
                            aria-describedby={
                                error ? 'cancellation-error' : undefined
                            }
                            readOnly={busy}
                            onChange={(event) => setNote(event.target.value)}
                        />
                    </div>
                )}
            </div>
            <GuardedActions
                guarded
                busy={busy}
                className="grid min-w-0 gap-1.5 border-t pt-2"
            >
                {error && (
                    <p
                        id="cancellation-error"
                        role="alert"
                        className="text-destructive"
                    >
                        {error}
                    </p>
                )}
                <HoldButton
                    duration={1200}
                    className="rounded-2xl bg-red-700 font-semibold text-white hover:bg-red-800"
                    disabled={!reason || blank || unsupported}
                    onConfirm={() => reason && confirm(reason, explanation)}
                >
                    <CircleX />
                    <span aria-live="polite">
                        {busy
                            ? 'Cancelling…'
                            : draft.length
                              ? 'Discard items and cancel bill'
                              : 'Confirm cancellation'}
                    </span>
                </HoldButton>
                <Button
                    variant="ghost"
                    className="h-11 rounded-2xl"
                    onClick={back}
                >
                    Back to order
                </Button>
            </GuardedActions>
        </>
    );
}

export default function BillOrders({
    inactive,
    visit,
    canViewDetails,
    bill,
    table,
    request,
    editGuests,
    close,
    children,
}: {
    inactive: boolean;
    visit: Visit;
    canViewDetails: boolean;
    bill: number;
    table: string;
    request: OrderRequest;
    editGuests?: () => void;
    close: (cancelled?: boolean) => void;
    children: ReactNode;
}) {
    const { guests } = visit;
    const [snapshot, setSnapshot] = useState<{
        visit: Visit;
        orders: Orders;
        canViewDetails: boolean;
    }>();
    const [receipt, setReceipt] = useState<Receipt>({});
    // Access can change without a new visit. Refresh the ticket without
    // treating the change as a manual opening on a shared terminal.
    const stale =
        !!snapshot &&
        (snapshot.canViewDetails !== canViewDetails ||
            snapshot.visit.canOrder !== visit.canOrder ||
            !matchesVisit(snapshot.visit, visit));
    // Keep the count signed by the server for cancellation review, even when
    // the floor can advance the visit without replacing a reviewed draft.
    if (
        snapshot &&
        !stale &&
        snapshot.visit.seatingVersion !== visit.seatingVersion
    )
        setSnapshot({ ...snapshot, visit });
    const orders = stale ? undefined : snapshot?.orders;
    const [pending, setPending] = useState<TicketOperation['action']>();
    const busy = pending !== undefined;
    const [failure, setFailed] = useState<{
        operation: TicketOperation;
        id?: string;
    }>();
    const [interruptedAdd, setInterruptedAdd] = useState<typeof failure>();
    const failed =
        stale && failure?.operation.action !== 'view'
            ? undefined
            : (failure ??
              (orders?.canOrder && !busy ? interruptedAdd : undefined));
    const [reconnecting, setReconnecting] = useState(false);
    const [filters, setFilters] = useState({ category: '', search: '' });
    const [detail, setDetail] = useState<{
        product?: Product;
        line?: Line;
        dish: Dish;
        savedNote?: string | null;
    }>();
    const [rejected, setRejected] = useState<Change>();
    const [invalidCancellation, setInvalidCancellation] =
        useState<Cancellation>();
    const [review, setReview] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const cancellationReview = orders?.cancellationReview;
    const tableChanged =
        orders?.cancellationReview !== undefined &&
        (orders.guests !== guests || orders.tableName !== table);
    if (confirming && !busy && tableChanged) {
        setConfirming(false);
        setReceipt({ issue: 'bill-changed' });
    }
    const reviewChanges =
        receipt.issue === 'bill-changed' && !!orders && !orders.awaitingPayment;
    const items = useRef<HTMLDivElement>(null);
    const running = useRef<RunningRequest | null>(null);
    useLayoutEffect(() => {
        // Wait for the receipt, but never repeat a write across a payment pause.
        if (stale && running.current) running.current.canRetry = false;
    }, [stale]);
    if (!visit.canOrder && !visit.awaitingPayment) {
        if (detail || rejected) dismiss();
        if (interruptedAdd) setInterruptedAdd(undefined);
        if (filters.search || filters.category)
            setFilters({ category: '', search: '' });
    }
    // Revalidate the original item, never turn an interrupted edit into an add.
    const line = orders?.draft.find((item) => item.id === detail?.line?.id);
    // A withdrawn offer says nothing about whether an earlier add committed.
    const product =
        orders?.menu.find(
            (item) =>
                item.id === (detail?.product?.id ?? detail?.line?.product_id),
        ) ??
        (pending === 'add' || failed?.operation.action === 'add'
            ? detail?.product
            : undefined);
    const missing = detail?.line ? !line : !product;
    if (stale && detail?.line && !rejected)
        setRejected({
            action: 'edit',
            line: detail.line.id,
            version: detail.line.version,
            ...detail.dish,
        });
    // An autosave can return after the waiter has continued typing.
    const saved =
        orders?.canOrder &&
        orders.draft.find((item) => item.id === rejected?.line);
    if (orders && rejected && !detail && !saved) setRejected(undefined);
    const conflict =
        saved &&
        (rejected?.action === 'edit' && detail
            ? { ...rejected, ...detail.dish }
            : rejected);
    function edit(line: Line) {
        setDetail({ line, dish: { quantity: line.quantity, note: line.note } });
    }
    function showTicket() {
        setReview(true);
        items.current?.parentElement?.scrollTo({ top: 0 });
        items.current?.scrollTo({ top: 0 });
    }
    function dismiss() {
        setDetail(undefined);
        setRejected(undefined);
    }
    async function apply(
        intent: TicketOperation,
        id?: string,
        automatic = false,
    ) {
        if (running.current || (stale && intent.action !== 'view')) return;
        const active = { controller: new AbortController(), canRetry: true };
        running.current = active;
        const checking = intent.action === 'review-bill';
        const operation: Operation = checking ? { action: 'view' } : intent;
        if (operation.action !== 'view' && !('review' in operation))
            id ??= randomUuid();
        const payload = { bill, ...operation, operation: id };
        const attempt = { operation: intent, id };
        // Neither a refresh nor a payment pause can confirm a lost add receipt.
        // Keep its payload and UUID until the server resolves that same operation.
        function rememberUnconfirmedAdd() {
            if (intent.action === 'add') setInterruptedAdd(attempt);
        }
        setPending(intent.action);
        setFailed(undefined);
        setInvalidCancellation(undefined);
        try {
            const response = await requestWithRetries(
                request,
                payload,
                active,
                () => {
                    rememberUnconfirmedAdd();
                    setReconnecting(true);
                },
                automatic,
            );
            if ('cancelled' in response) return close(true);
            if (active.controller.signal.aborted) return;
            const { issue, sent, alreadySent, warnings, ...next } = response;
            if (operation.action === 'add' && issue !== 'bill-changed')
                setInterruptedAdd(undefined);
            // A read that cannot even satisfy its starting visit needs a manual
            // retry. A newer floor arriving in flight is checked during render.
            if (
                operation.action === 'view' &&
                next.seatingVersion <= visit.seatingVersion &&
                !matchesVisit(next, visit)
            )
                throw new Error('Stale bill read');
            setSnapshot({ visit: next, orders: next, canViewDetails });
            if (stale) {
                setConfirming(false);
                setReview(false);
                if (receipt.issue) setReceipt({});
                return;
            }
            // A floor refresh can show the new name or count before the ticket catches up.
            const reviewedTable =
                tableChanged &&
                next.cancellationReview !== undefined &&
                next.tableName === table &&
                next.guests === guests &&
                next.review === orders.review;
            const changed =
                (checking ||
                    (reviewChanges &&
                        operation.action === 'view' &&
                        !reviewedTable)) &&
                (next.checkoutReview !== orders?.checkoutReview ||
                    next.cancellationReview !== cancellationReview);
            const result = changed ? 'bill-changed' : issue;
            setReceipt({ issue: result, sent, alreadySent, warnings });
            if (
                (!next.checkoutReview && !next.cancellationReview) ||
                next.awaitingPayment ||
                result ||
                alreadySent
            )
                setConfirming(false);
            else if (checking) setConfirming(true);
            if (operation.action === 'resume-ordering' && !result)
                setReview(false);
            if (result || sent || alreadySent || operation.action === 'discard')
                showTicket();
            if (result === 'conflict' && 'line' in operation)
                setRejected(operation);
            else if (operation.action === 'edit' && !result && !rejected) {
                // Remember the raw input the server normalized without moving the caret.
                setDetail(
                    (current) =>
                        current && { ...current, savedNote: operation.note },
                );
            } else if (
                (operation.action === 'add' || 'line' in operation) &&
                (!result || !detail)
            )
                dismiss();
        } catch (error) {
            if (active.controller.signal.aborted) return;
            if (operation.action === 'cancel') {
                if (error instanceof Response && error.status === 422) {
                    setInvalidCancellation(operation);
                    return;
                }
                setConfirming(false);
            }
            rememberUnconfirmedAdd();
            setFailed(attempt);
            if (!detail) showTicket();
        } finally {
            if (running.current === active) {
                running.current = null;
                setPending(undefined);
                setReconnecting(false);
            }
        }
    }
    const retry = failed
        ? () => void apply(failed.operation, failed.id)
        : undefined;
    const load = useEffectEvent(
        (automatic: boolean) =>
            void apply({ action: 'view' }, undefined, automatic),
    );
    const catalog = orders?.canOrder && !review && !failed && !conflict;
    const backToMenu = !catalog && orders?.canOrder && !failed;
    function showMenu() {
        setConfirming(false);
        setReview(false);
    }
    function reviewBill(active: boolean) {
        showTicket();
        if (active) void apply({ action: 'review-bill' });
        else setConfirming(false);
    }
    useEffect(() => {
        load(false);
        return () => {
            running.current?.controller.abort();
            running.current = null;
        };
    }, [bill]);
    const needsRead = stale && !busy && !failed;
    useEffect(() => {
        if (needsRead) load(true);
    }, [needsRead]);
    useEffect(() => {
        if (
            !failure ||
            failure.operation.action === 'cancel' ||
            stale ||
            navigator.onLine
        )
            return;
        const resume = () => void apply(failure.operation, failure.id, true);
        window.addEventListener('online', resume);
        return () => window.removeEventListener('online', resume);
    }, [failure, stale]);
    const notice =
        receipt.issue === 'bill-changed'
            ? cancellationReview
                ? 'This bill changed. Review the table name, guest count and unsent items before continuing.'
                : 'This bill changed. Review the current total and items before continuing.'
            : receipt.alreadySent
              ? `Round ${receipt.alreadySent} was already sent.`
              : receipt.sent
                ? `Round ${receipt.sent} sent.`
                : receipt.issue === 'changed'
                  ? 'The round changed on another device. Review the updated items and send again.'
                  : receipt.issue === 'gone'
                    ? 'This item was removed or sent on another device.'
                    : receipt.issue === 'unavailable'
                      ? 'An item is unavailable. Nothing was submitted.'
                      : '';
    return (
        <section
            data-workspace
            className="mx-auto flex min-h-0 w-full max-w-[1440px] flex-1 flex-col bg-white dark:bg-zinc-900"
        >
            <header className="flex items-center gap-2 px-3 py-1 md:px-5">
                <Button
                    variant="ghost"
                    disabled={busy || (backToMenu && !!conflict)}
                    className="-ml-2 h-11 rounded-full px-2 text-orange-700 dark:text-orange-400"
                    aria-label={backToMenu ? 'Back to menu' : 'Tables'}
                    onClick={backToMenu ? showMenu : () => close()}
                >
                    <ArrowLeft />
                    {backToMenu ? 'Menu' : 'Tables'}
                </Button>
                <div className="ml-auto flex min-w-0 items-baseline gap-x-2">
                    <h2 className="max-h-[3lh] overflow-y-auto text-right text-lg leading-tight font-bold tracking-tight wrap-anywhere">
                        Table {table}
                    </h2>
                    {catalog && (
                        <span className="shrink-0 text-sm text-muted-foreground">
                            {guests} {guests === 1 ? 'guest' : 'guests'}
                        </span>
                    )}
                </div>
                {!catalog && !failed && !conflict && !confirming && (
                    <Button
                        variant="ghost"
                        className={icon}
                        disabled={busy}
                        aria-label="Refresh bill"
                        onClick={() => void apply({ action: 'view' })}
                    >
                        <RefreshCw />
                    </Button>
                )}
            </header>
            {orders?.canOrder && (
                <GuardedActions
                    className="contents"
                    guarded={!!orders.checkoutReview}
                >
                    <Catalog
                        orders={orders}
                        hidden={!catalog}
                        filters={filters}
                        setFilters={setFilters}
                        pick={(product) =>
                            setDetail({
                                product,
                                dish: { quantity: 1, note: null },
                            })
                        }
                        quick={(p) =>
                            void apply({
                                action: 'add',
                                product: p.id,
                                quantity: 1,
                                note: null,
                            })
                        }
                        disabled={busy}
                    />
                    {catalog && (
                        <div className="border-t px-3 py-2 pb-[max(8px,env(safe-area-inset-bottom))]">
                            <Button
                                className={cn(primary, 'w-full rounded-full')}
                                onClick={showTicket}
                            >
                                <ReceiptText />
                                Review order{' '}
                                {orders.draft.length > 0 &&
                                    `· ${subtotal(orders.draft)}`}
                            </Button>
                        </div>
                    )}
                </GuardedActions>
            )}
            {!catalog && (
                <aside
                    id="order-ticket"
                    aria-label="Ticket"
                    className={cn(
                        'flex min-h-0 flex-1 flex-col px-3 pb-[max(8px,env(safe-area-inset-bottom))] text-sm wrap-anywhere tabular-nums md:px-5',
                        confirming &&
                            cancellationReview &&
                            'mx-auto w-full max-w-2xl',
                    )}
                >
                    {failed?.operation.action === 'cancel' ? (
                        <div role="alert" className="grid gap-3">
                            Could not confirm cancellation. Check the bill
                            before trying again.
                            <Button
                                onClick={() => void apply({ action: 'view' })}
                            >
                                Check bill
                            </Button>
                        </div>
                    ) : failed ? (
                        <div role="alert" className="grid gap-3">
                            {failed.operation.action === 'view' ||
                            failed.operation.action === 'review-bill'
                                ? 'Could not load the bill.'
                                : 'Could not confirm the change. You can safely retry.'}
                            <Button onClick={retry}>Retry</Button>
                        </div>
                    ) : pending === 'review-bill' ? (
                        <p role="status">Checking total and unsent items…</p>
                    ) : !orders ? (
                        <p role="status">Loading items…</p>
                    ) : confirming && cancellationReview ? (
                        <CancellationReview
                            draft={orders.draft}
                            rejected={invalidCancellation}
                            busy={busy}
                            confirm={(reason, note) =>
                                void apply({
                                    action: 'cancel',
                                    review: cancellationReview,
                                    reason,
                                    note,
                                })
                            }
                            back={() => reviewBill(false)}
                        >
                            {children}
                        </CancellationReview>
                    ) : (
                        <>
                            <div
                                ref={items}
                                className="min-h-0 grow space-y-3 overflow-y-auto overscroll-contain border-t pb-2"
                            >
                                <details
                                    open={inactive || !orders.canOrder}
                                    className="group border-b text-xs text-muted-foreground"
                                >
                                    <summary
                                        aria-label="Table details"
                                        className="flex min-h-11 cursor-pointer list-none items-center gap-2 text-sm font-medium"
                                    >
                                        <ChevronDown className="size-4 group-open:rotate-180" />
                                        Table details
                                        <span className="ml-auto">
                                            {guests}{' '}
                                            {guests === 1 ? 'guest' : 'guests'}
                                        </span>
                                    </summary>
                                    <div className="space-y-1 pb-2">
                                        <strong>Table {table}</strong>
                                        {children}
                                        {editGuests &&
                                            !orders.awaitingPayment &&
                                            !reviewChanges &&
                                            !confirming && (
                                                <Button
                                                    variant="ghost"
                                                    className="-ml-3 h-11 text-orange-700 dark:text-orange-400"
                                                    disabled={busy}
                                                    onClick={editGuests}
                                                >
                                                    <Pencil />
                                                    Update guest count
                                                </Button>
                                            )}
                                    </div>
                                </details>
                                {notice && (
                                    <p
                                        role="status"
                                        className="rounded-xl bg-orange-50 p-3 text-orange-950"
                                    >
                                        {notice}{' '}
                                        {!orders.rounds &&
                                            receipt.warnings?.join(' ')}
                                    </p>
                                )}
                                {reconnecting && (
                                    <p role="status">Reconnecting…</p>
                                )}
                                {(orders.awaitingPayment || confirming) && (
                                    <div
                                        role="status"
                                        className="space-y-1 rounded-2xl bg-amber-50 p-4 text-amber-950 dark:bg-amber-950 dark:text-amber-100"
                                    >
                                        <h3 className="text-base font-bold">
                                            {orders.awaitingPayment
                                                ? 'Awaiting payment'
                                                : orders.draft.length
                                                  ? 'You have unsent items'
                                                  : 'Review the confirmed total'}
                                        </h3>
                                        <p>
                                            {orders.awaitingPayment
                                                ? 'Ordering is paused. The table stays occupied.'
                                                : orders.draft.length
                                                  ? 'Send or discard these items before confirming the bill request.'
                                                  : 'Confirming pauses orders and guest count changes. The table stays occupied. No payment is recorded.'}
                                        </p>
                                    </div>
                                )}
                                {conflict && saved ? (
                                    <fieldset
                                        disabled={busy}
                                        role="alert"
                                        className="grid min-w-0 gap-3 rounded-2xl border border-amber-400 p-4"
                                    >
                                        <strong>
                                            {receipt.issue === 'conflict'
                                                ? `${saved.name} changed on another device`
                                                : `Review changes to ${saved.name}`}
                                        </strong>
                                        <p>
                                            Saved: {saved.quantity} ·{' '}
                                            {saved.note || 'No note'}
                                        </p>
                                        <p>
                                            Proposed:{' '}
                                            {conflict.action === 'remove'
                                                ? 'Remove item'
                                                : `${conflict.quantity} · ${conflict.note || 'No note'}`}
                                        </p>
                                        <Button
                                            variant="outline"
                                            className="h-11 rounded-xl"
                                            onClick={dismiss}
                                        >
                                            Keep saved
                                        </Button>
                                        <Button
                                            className={primary}
                                            onClick={() =>
                                                void apply({
                                                    ...conflict,
                                                    version: saved.version,
                                                })
                                            }
                                        >
                                            Use proposed change
                                        </Button>
                                    </fieldset>
                                ) : (
                                    <>
                                        {(orders.draft.length > 0 ||
                                            (orders.canOrder &&
                                                !confirming)) && (
                                            <fieldset
                                                disabled={busy}
                                                className="min-w-0 space-y-3"
                                            >
                                                <h3 className="font-semibold text-orange-800 dark:text-orange-300">
                                                    Unsent ·{' '}
                                                    {orders.draft.length}
                                                </h3>
                                                {!orders.draft.length && (
                                                    <p className="text-muted-foreground">
                                                        Select a product to
                                                        start a round.
                                                    </p>
                                                )}
                                                {orders.draft.map((item) => (
                                                    <DraftItem
                                                        key={item.id}
                                                        item={item}
                                                        canOrder={
                                                            orders.canOrder
                                                        }
                                                        edit={
                                                            orders.canOrder &&
                                                            !confirming &&
                                                            !reviewChanges
                                                                ? () =>
                                                                      edit(item)
                                                                : undefined
                                                        }
                                                        apply={apply}
                                                    />
                                                ))}
                                            </fieldset>
                                        )}
                                        {!orders.canOrder &&
                                            !orders.draft.length &&
                                            !orders.rounds?.length && (
                                                <p className="text-muted-foreground">
                                                    {orders.rounds
                                                        ? 'No items yet.'
                                                        : 'No unsent items.'}
                                                </p>
                                            )}
                                        {orders.rounds?.map((round) => (
                                            <section
                                                key={round.number}
                                                className="space-y-3"
                                            >
                                                <h3 className="font-semibold text-muted-foreground">
                                                    Round {round.number} · #
                                                    {round.order}
                                                </h3>
                                                {round.lines.map((item) => (
                                                    <Item
                                                        key={item.id}
                                                        line={item}
                                                    />
                                                ))}
                                            </section>
                                        ))}
                                    </>
                                )}
                            </div>
                            <footer className="border-t pt-2">
                                <GuardedActions
                                    className="grid min-w-0 gap-1.5"
                                    key={`${orders.checkoutReview}:${confirming}:${reviewChanges}`}
                                    guarded={
                                        !!(
                                            orders.checkoutReview ||
                                            cancellationReview
                                        )
                                    }
                                    busy={busy}
                                >
                                    {orders.total !== undefined && (
                                        <strong className="flex flex-wrap justify-between gap-1 text-base">
                                            <span>Confirmed total</span>
                                            <span>
                                                {orders.currency} {orders.total}
                                            </span>
                                        </strong>
                                    )}
                                    {reviewChanges && (
                                        <Button
                                            className={primary}
                                            onClick={() =>
                                                void apply({ action: 'view' })
                                            }
                                        >
                                            Review changes
                                        </Button>
                                    )}
                                    {orders.canOrder &&
                                        !reviewChanges &&
                                        !conflict &&
                                        orders.draft.length > 0 && (
                                            <HoldButton
                                                key={orders.review}
                                                className={primary}
                                                disabled={orders.draft.some(
                                                    (item) => !item.available,
                                                )}
                                                onConfirm={() =>
                                                    void apply({
                                                        action: 'send',
                                                        review: orders.review,
                                                    })
                                                }
                                            >
                                                Send to preparation ·{' '}
                                                {subtotal(orders.draft)}
                                            </HoldButton>
                                        )}
                                    {cancellationReview &&
                                        !conflict &&
                                        !reviewChanges && (
                                            <Button
                                                variant="outline"
                                                className="h-12 rounded-2xl text-red-800 hover:text-red-900 dark:text-red-300 dark:hover:text-red-200"
                                                onClick={() => reviewBill(true)}
                                            >
                                                <CircleX /> Cancel bill
                                            </Button>
                                        )}
                                    {orders.checkoutReview &&
                                        !conflict &&
                                        !reviewChanges && (
                                            <CheckoutActions
                                                orders={orders}
                                                review={orders.checkoutReview}
                                                checkout={confirming}
                                                apply={apply}
                                                onReview={reviewBill}
                                            />
                                        )}
                                </GuardedActions>
                            </footer>
                        </>
                    )}
                </aside>
            )}
            {orders?.canOrder && detail && missing && (
                <Dialog open onOpenChange={dismiss}>
                    <DialogContent className="max-h-[90dvh] overflow-auto rounded-2xl p-5 wrap-anywhere sm:max-w-sm">
                        <DialogTitle className="pr-6 leading-snug">
                            Table {table} ·{' '}
                            {detail.dish.quantity > 0 &&
                                `${detail.dish.quantity} × `}
                            {detail.line?.name ?? detail.product?.name}
                        </DialogTitle>
                        <DialogDescription role="alert">
                            {detail.line
                                ? 'This item was removed or sent. You can no longer edit it.'
                                : 'This product is no longer available. Nothing was added.'}
                        </DialogDescription>
                        {detail.dish.note && (
                            <div className="grid gap-2">
                                <Label htmlFor="dish-note">Your note</Label>
                                <textarea
                                    id="dish-note"
                                    readOnly
                                    rows={3}
                                    className="w-full resize-none rounded-xl border bg-muted/50 p-3"
                                    value={detail.dish.note}
                                />
                            </div>
                        )}
                        <Button className={primary} onClick={dismiss}>
                            Done
                        </Button>
                    </DialogContent>
                </Dialog>
            )}
            {orders?.canOrder && detail && !missing && (
                <DishDetail
                    table={table}
                    dish={detail.dish}
                    savedNote={detail.savedNote}
                    retry={retry}
                    failedEdit={
                        failed?.operation.action === 'edit'
                            ? failed.operation
                            : undefined
                    }
                    reconnecting={reconnecting}
                    review={
                        conflict && conflict.action === 'edit'
                            ? () => {
                                  setRejected(conflict);
                                  setDetail(undefined);
                                  showTicket();
                              }
                            : undefined
                    }
                    setDish={(dish) => setDetail({ ...detail, dish })}
                    product={product}
                    line={line}
                    currency={orders.currency}
                    busy={busy}
                    close={dismiss}
                    apply={apply}
                />
            )}
        </section>
    );
}
