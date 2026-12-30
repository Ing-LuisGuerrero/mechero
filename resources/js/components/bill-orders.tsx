import {
    ArrowLeft,
    ReceiptText,
    ChevronDown,
    ChevronRight,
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
    useRef,
    useState,
    type ReactNode,
} from 'react';
import HoldButton from '@/components/hold-button';
import ServiceDrawer from '@/components/service-drawer';
import { Button } from '@/components/ui/button';
import { DialogDescription, DialogTitle } from '@/components/ui/dialog';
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
const cancellationReasons = {
    'opened-by-mistake': 'Opened by mistake',
    'guests-left-before-ordering': 'Guests left before ordering',
    'duplicate-seating': 'Duplicate seating',
    other: 'Other',
};
type Operation =
    | Change
    | { action: 'view' }
    | { action: 'cancel'; review: string; reason: string; note: string | null }
    | {
          action: 'send' | 'discard' | 'request-payment' | 'resume-ordering';
          review: string;
      }
    | ({ action: 'add'; product: number } & Dish);
type TicketOperation =
    | Operation
    | { action: 'review-checkout' }
    | { action: 'review-cancel' };
export type Orders = {
    cancellationReview?: string;
    seatingVersion: number;
    tableName: string;
    guests: number;
    canOrder: boolean;
    awaitingPayment: boolean;
    checkoutReview?: string | null;
    currency: string | null;
    menu: Product[];
    draft: Line[];
    review: string;
    total?: string;
    rounds?: { number: number; order: number; lines: Line[] }[];
    issue?: 'unavailable' | 'changed' | 'gone' | 'conflict' | 'bill-changed';
    alreadySent?: number;
    sent?: number;
    warnings?: string[];
};
export type OrderRequest = (
    operation: Operation & { bill: number; operation?: string },
    signal: AbortSignal,
    automaticRetry: boolean,
) => Promise<Orders | { cancelled: true }>;

async function requestWithRetries(
    request: OrderRequest,
    payload: Parameters<OrderRequest>[0],
    signal: AbortSignal,
    reconnect: () => void,
    resumedOnline: boolean,
) {
    const delays = [500, 1500];
    for (let attempt = 0; ; attempt++) {
        signal.throwIfAborted();
        try {
            return await request(
                payload,
                AbortSignal.any([signal, AbortSignal.timeout(10000)]),
                resumedOnline || attempt > 0,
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
                payload.action === 'cancel' ||
                attempt >= delays.length ||
                signal.aborted
            )
                throw error;
            reconnect();
            await new Promise((resolve) =>
                window.setTimeout(resolve, delays[attempt]),
            );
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

function Catalog({
    orders,
    hidden,
    pick,
    quick,
    disabled,
}: {
    orders: Orders;
    hidden: boolean;
    pick: (product: Product) => void;
    quick: (product: Product) => void;
    disabled: boolean;
}) {
    const [category, setCategory] = useState<string>();
    const [search, setSearch] = useState('');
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
                            setSearch(e.target.value);
                            e.currentTarget.closest('section')?.scrollTo(0, 0);
                        }}
                    />
                </div>
                <div className="relative w-[38%] max-w-52">
                    <select
                        aria-label="Category"
                        value={active ?? ''}
                        onChange={(e) => {
                            setCategory(e.target.value || undefined);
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
    orders,
    busy,
    rejected,
    apply,
    back,
    children,
}: {
    orders: Orders;
    busy: boolean;
    rejected: boolean;
    apply: (operation: Operation) => void;
    back: () => void;
    children: ReactNode;
}) {
    const [reason, setReason] = useState('');
    const [note, setNote] = useState('');
    const other = reason === 'other';
    const invalid =
        other &&
        (note.includes('\0') ||
            !/[^\s\p{Cc}\p{Cf}\p{Default_Ignorable_Code_Point}\u2800\u{1D159}]/u.test(
                note,
            ));
    const input = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (rejected) input.current?.focus();
        input.current?.scrollIntoView({ block: 'nearest' });
    }, [other, rejected, invalid]);
    return (
        <>
            <div className="min-h-0 grow space-y-4 overflow-y-auto overscroll-contain border-t py-3">
                <h3 className="text-lg font-bold">Cancel bill?</h3>
                <fieldset
                    disabled={busy}
                    className="min-w-0 space-y-1 text-muted-foreground"
                >
                    {children}
                </fieldset>
                <p className="rounded-2xl bg-amber-50 p-3 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
                    This ends the visit without taking payment. Only active
                    tables become available again.
                </p>
                {orders.draft.length > 0 && (
                    <section className="space-y-3">
                        <h4 className="font-semibold text-red-800 dark:text-red-300">
                            Unsent items to discard · {orders.draft.length}
                        </h4>
                        {orders.draft.map((line) => (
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
                    {Object.entries(cancellationReasons).map(
                        ([value, label]) => (
                            <label
                                key={value}
                                className="flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 has-checked:border-orange-600 has-checked:bg-orange-50 dark:has-checked:bg-orange-950"
                            >
                                <input
                                    type="radio"
                                    name="reason"
                                    required
                                    value={value}
                                    checked={reason === value}
                                    onChange={() => setReason(value)}
                                    className="size-4 shrink-0 accent-orange-700"
                                />
                                {label}
                            </label>
                        ),
                    )}
                </fieldset>
                {other && (
                    <div className="grid gap-2">
                        <Label htmlFor="cancellation-note">
                            Note (required)
                        </Label>
                        <Input
                            ref={input}
                            id="cancellation-note"
                            className="h-11 scroll-mb-3 rounded-xl"
                            readOnly={busy}
                            required
                            maxLength={1000}
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                        />
                    </div>
                )}
            </div>
            <GuardedActions
                guarded={false}
                busy={busy}
                className="grid min-w-0 gap-1.5 border-t pt-2"
            >
                {rejected ? (
                    <p role="alert">
                        Check the cancellation reason and note, then try again.
                    </p>
                ) : (
                    invalid &&
                    note && (
                        <p role="alert">
                            Enter a note with visible text and no null
                            characters.
                        </p>
                    )
                )}
                <HoldButton
                    key={JSON.stringify([reason, note])}
                    disabled={!reason || invalid}
                    duration={1200}
                    className="rounded-2xl bg-red-700 font-semibold text-white hover:bg-red-800"
                    onConfirm={() =>
                        apply({
                            action: 'cancel',
                            review: orders.cancellationReview!,
                            reason,
                            note: other ? note.trim() : null,
                        })
                    }
                >
                    {busy
                        ? 'Cancelling…'
                        : orders.draft.length
                          ? 'Discard items and cancel bill'
                          : 'Confirm cancellation'}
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
    guests,
    seatingVersion,
    onCancelled,
    bill,
    table,
    request,
    editGuests,
    close,
    children,
}: {
    inactive: boolean;
    guests: number;
    seatingVersion: number;
    onCancelled: () => void;
    bill: number;
    table: string;
    request: OrderRequest;
    editGuests?: () => void;
    close: () => void;
    children: ReactNode;
}) {
    const [orders, setOrders] = useState<Orders>();
    const [pending, setPending] = useState<TicketOperation['action']>();
    const busy = pending !== undefined;
    const [failed, setFailed] = useState<{
        operation: TicketOperation;
        id?: string;
    }>();
    const [reconnecting, setReconnecting] = useState(false);
    const [detail, setDetail] = useState<{
        product?: Product;
        line?: number;
        dish: Dish;
        savedNote?: string | null;
    }>();
    const [rejected, setRejected] = useState<Change>();
    const [review, setReview] = useState(false);
    const [checkout, setCheckout] = useState(false);
    const [cancellation, setCancellation] = useState<'review' | 'invalid'>();
    const changed =
        !!cancellation &&
        !!orders &&
        (seatingVersion > orders.seatingVersion ||
            orders.tableName !== table ||
            orders.guests !== guests);
    const reviewChanges =
        changed ||
        (orders?.issue === 'bill-changed' && !orders.awaitingPayment);
    const items = useRef<HTMLDivElement>(null);
    const running = useRef<AbortController | null>(null);
    // An autosave can return after the waiter has continued typing.
    const conflict =
        rejected?.action === 'edit' && detail
            ? { ...rejected, ...detail.dish }
            : rejected;
    const saved = orders?.draft.find((line) => line.id === conflict?.line);
    const line = orders?.draft.find((item) => item.id === detail?.line);
    function edit({ id, quantity, note }: Line) {
        setDetail({ line: id, dish: { quantity, note } });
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
        resumedOnline = false,
    ) {
        if (running.current) return;
        const controller = new AbortController();
        running.current = controller;
        const operation: Operation =
            intent.action === 'review-checkout' ||
            intent.action === 'review-cancel'
                ? { action: 'view' }
                : intent;
        if (operation.action !== 'view' && !('review' in operation))
            id ??= randomUuid();
        const payload = { bill, ...operation, operation: id };
        setPending(intent.action);
        setFailed(undefined);
        try {
            const response = await requestWithRetries(
                request,
                payload,
                controller.signal,
                () => setReconnecting(true),
                resumedOnline,
            );
            if (controller.signal.aborted) return;
            if ('cancelled' in response) {
                onCancelled();
                return;
            }
            setCancellation(
                intent.action === 'review-cancel' && response.cancellationReview
                    ? 'review'
                    : undefined,
            );
            const checking = intent.action === 'review-checkout';
            const next: Orders =
                (checking || (reviewChanges && operation.action === 'view')) &&
                response.checkoutReview !== orders?.checkoutReview
                    ? { ...response, issue: 'bill-changed' }
                    : response;
            setOrders(next);
            if (
                !next.checkoutReview ||
                next.awaitingPayment ||
                next.issue ||
                next.alreadySent
            )
                setCheckout(false);
            else if (checking) setCheckout(true);
            if (operation.action === 'resume-ordering' && !next.issue)
                setReview(false);
            if (
                next.issue ||
                next.sent ||
                next.alreadySent ||
                operation.action === 'discard'
            )
                requestAnimationFrame(showTicket);
            if (next.issue === 'conflict' && 'line' in operation)
                setRejected(operation);
            else if (
                operation.action !== 'edit' ||
                next.issue ||
                rejected ||
                !next.canOrder
            )
                dismiss();
            else {
                // Remember the raw input the server normalized without moving the caret.
                setDetail(
                    (current) =>
                        current && { ...current, savedNote: operation.note },
                );
            }
        } catch (error) {
            if (controller.signal.aborted) return;
            if (
                intent.action === 'cancel' &&
                error instanceof Response &&
                error.status === 422
            ) {
                setCancellation('invalid');
                return;
            }
            setCancellation(undefined);
            setFailed({ operation: intent, id });
            if (!detail) requestAnimationFrame(showTicket);
        } finally {
            if (running.current === controller) {
                running.current = null;
                setPending(undefined);
                setReconnecting(false);
            }
        }
    }
    const retry = failed
        ? () =>
              void apply(
                  failed.operation.action === 'cancel'
                      ? { action: 'view' }
                      : failed.operation,
                  failed.id,
              )
        : undefined;
    const load = useEffectEvent(() => void apply({ action: 'view' }));
    const catalog = orders?.canOrder && !review && !failed && !conflict;
    const backToMenu = !catalog && orders?.canOrder && !failed;
    function showMenu() {
        setCancellation(undefined);
        setCheckout(false);
        setReview(false);
    }
    useEffect(() => {
        load();
        return () => {
            running.current?.abort();
            running.current = null;
        };
    }, [bill]);
    useEffect(() => {
        if (!failed || failed.operation.action === 'cancel' || navigator.onLine)
            return;
        const resume = () => void apply(failed.operation, failed.id, true);
        window.addEventListener('online', resume);
        return () => window.removeEventListener('online', resume);
    }, [failed]);
    const notice =
        changed || orders?.issue === 'bill-changed'
            ? 'This bill changed. Review the current total and items before continuing.'
            : orders?.alreadySent
              ? `Round ${orders.alreadySent} was already sent.`
              : orders?.sent
                ? `Round ${orders.sent} sent.`
                : orders?.issue === 'changed'
                  ? 'The round changed on another device. Review the updated items and send again.'
                  : orders?.issue === 'gone'
                    ? 'This item was removed or sent on another device.'
                    : orders?.issue === 'unavailable'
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
                    onClick={backToMenu ? showMenu : close}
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
                {!catalog &&
                    !failed &&
                    !conflict &&
                    !checkout &&
                    !cancellation && (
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
                    className="flex min-h-0 flex-1 flex-col px-3 pb-[max(8px,env(safe-area-inset-bottom))] text-sm wrap-anywhere tabular-nums md:px-5"
                >
                    {failed?.operation.action === 'cancel' ? (
                        <div role="alert" className="grid gap-3">
                            Could not confirm cancellation.
                            <Button onClick={retry}>Check bill</Button>
                        </div>
                    ) : failed ? (
                        <div role="alert" className="grid gap-3">
                            {failed.operation.action === 'view' ||
                            failed.operation.action === 'review-cancel' ||
                            failed.operation.action === 'review-checkout'
                                ? 'Could not load the bill.'
                                : 'Could not confirm the change. You can safely retry.'}
                            <Button onClick={retry}>Retry</Button>
                        </div>
                    ) : pending === 'review-checkout' ||
                      pending === 'review-cancel' ? (
                        <p role="status">Checking total and unsent items…</p>
                    ) : !orders ? (
                        <p role="status">Loading items…</p>
                    ) : cancellation &&
                      !changed &&
                      orders.cancellationReview ? (
                        <div
                            className="contents"
                            onChange={() => setCancellation('review')}
                        >
                            <CancellationReview
                                orders={orders}
                                busy={pending === 'cancel'}
                                rejected={cancellation === 'invalid'}
                                apply={apply}
                                back={() => setCancellation(undefined)}
                            >
                                {children}
                            </CancellationReview>
                        </div>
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
                                            !checkout && (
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
                                            orders.warnings?.join(' ')}
                                    </p>
                                )}
                                {reconnecting && (
                                    <p role="status">Reconnecting…</p>
                                )}
                                {(orders.awaitingPayment || checkout) && (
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
                                            {orders.issue === 'conflict'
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
                                            (orders.canOrder && !checkout)) && (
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
                                                            !checkout &&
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
                                    key={`${orders.checkoutReview}:${checkout}:${reviewChanges}`}
                                    guarded={!!orders.checkoutReview}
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
                                    {orders.cancellationReview &&
                                        !reviewChanges &&
                                        !conflict &&
                                        !checkout && (
                                            <Button
                                                variant="outline"
                                                className="min-h-11 rounded-2xl text-red-700 dark:text-red-300"
                                                onClick={() =>
                                                    void apply({
                                                        action: 'review-cancel',
                                                    })
                                                }
                                            >
                                                Cancel bill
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
                                    {orders.checkoutReview &&
                                        !conflict &&
                                        !reviewChanges && (
                                            <CheckoutActions
                                                orders={orders}
                                                review={orders.checkoutReview}
                                                checkout={checkout}
                                                apply={apply}
                                                onReview={(active) => {
                                                    showTicket();
                                                    if (active)
                                                        void apply({
                                                            action: 'review-checkout',
                                                        });
                                                    else setCheckout(false);
                                                }}
                                            />
                                        )}
                                </GuardedActions>
                            </footer>
                        </>
                    )}
                </aside>
            )}
            {orders && detail && (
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
                        conflict?.action === 'edit'
                            ? () => {
                                  setRejected(conflict);
                                  setDetail(undefined);
                                  requestAnimationFrame(showTicket);
                              }
                            : undefined
                    }
                    setDish={(dish) => setDetail({ ...detail, dish })}
                    product={
                        detail.product ??
                        orders.menu.find((p) => p.id === line?.product_id)
                    }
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
