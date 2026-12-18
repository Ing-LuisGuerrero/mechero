import {
    ArrowDown,
    ArrowLeft,
    ChevronDown,
    ChevronRight,
    Minus,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Trash2,
    UsersRound,
    X,
} from 'lucide-react';
import {
    useEffect,
    useEffectEvent,
    useRef,
    useState,
    type PointerEvent,
    type ReactNode,
} from 'react';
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
    operation: Operation & { bill: number; operation?: string },
    signal: AbortSignal,
    automaticRetry: boolean,
) => Promise<Orders>;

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
    back,
    ticket,
    pick,
    quick,
    disabled,
}: {
    orders: Orders;
    hidden: boolean;
    back: () => void;
    ticket: () => void;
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
            className="min-w-0 flex-1 space-y-4 p-3 sm:p-6"
        >
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    variant="ghost"
                    className="h-11 rounded-full"
                    disabled={disabled}
                    onClick={back}
                >
                    <ArrowLeft />
                    Back
                </Button>
                <h2 className="grow text-2xl font-bold tracking-tight sm:text-3xl">
                    Menu
                </h2>
                <Button
                    variant="outline"
                    className="h-11 rounded-full lg:hidden"
                    onClick={ticket}
                >
                    Ticket {orders.draft.length || ''}
                    <ArrowDown />
                </Button>
                <div className="relative w-full sm:w-60">
                    <Search className="absolute top-3 left-3 size-5 text-zinc-500" />
                    <Input
                        type="search"
                        className="h-11 rounded-full bg-white pl-10 dark:bg-zinc-900"
                        aria-label="Search menu"
                        placeholder="Search menu"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                </div>
            </div>
            <div
                className="flex [scrollbar-width:thin] gap-2 overflow-x-auto"
                role="group"
                aria-label="Categories"
            >
                {[undefined, ...categories].map((c) => (
                    <Button
                        key={JSON.stringify(c) ?? 'all'}
                        variant="ghost"
                        className="h-11 max-w-full shrink-0 rounded-full border bg-white font-semibold aria-pressed:bg-zinc-800 aria-pressed:text-white dark:bg-zinc-900 dark:aria-pressed:bg-white dark:aria-pressed:text-zinc-900"
                        aria-pressed={active === c}
                        onClick={() => setCategory(c)}
                    >
                        <span className="truncate">{c ?? 'All'}</span>
                    </Button>
                ))}
            </div>
            <fieldset
                disabled={disabled}
                className="grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-3 lg:gap-4"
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
                                className="flex min-h-36 w-full flex-col items-start gap-3 rounded-[20px] p-3 text-left wrap-anywhere sm:min-h-44 sm:p-5"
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

function DrawerHandle({
    compact,
    disabled,
    toggle,
    dismiss,
    blocked,
}: {
    compact: boolean;
    disabled: boolean;
    toggle: () => void;
    dismiss: () => void;
    blocked: string | undefined;
}) {
    const start = useRef<number | null>(null);
    const [cue, setCue] = useState('');
    function drag(e: PointerEvent<HTMLButtonElement>, release = false) {
        if (start.current === null || !e.isPrimary) return;
        const sheet = e.currentTarget.parentElement!;
        const delta = e.clientY - start.current;
        const close = compact && delta >= 92 && !blocked;
        const snap = compact ? delta <= -56 : delta >= 56;
        if (
            release ||
            e.type === 'pointercancel' ||
            e.type === 'lostpointercapture'
        ) {
            start.current = null;
            setCue('');
            if (release && close) return dismiss();
            sheet.style.removeProperty('--pull');
            sheet.style.removeProperty('transition');
            if (release && (snap || (!cue && Math.abs(delta) < 5))) toggle();
            return;
        }
        if (Math.abs(delta) < 5 && !cue) return;
        const distance = compact
            ? Math.min(delta, blocked ? 16 : 160)
            : Math.max(-10, delta);
        sheet.style.transition = 'none';
        sheet.style.setProperty('--pull', `${distance}px`);
        const action = !compact ? 'collapse' : delta < 0 ? 'expand' : 'close';
        setCue(
            blocked && action === 'close'
                ? blocked
                : `${close || snap ? 'Release' : 'Pull'} to ${action}`,
        );
    }
    return (
        <button
            className="relative flex h-12 w-full shrink-0 touch-none items-center justify-center select-none lg:hidden"
            aria-label={compact ? 'Expand product' : 'Collapse product'}
            aria-expanded={!compact}
            disabled={disabled}
            onPointerDown={(e) => {
                if (disabled || !e.isPrimary || e.button !== 0) return;
                e.currentTarget.setPointerCapture(e.pointerId);
                start.current = e.clientY;
            }}
            onPointerMove={(e) => drag(e)}
            onPointerUp={(e) => drag(e, true)}
            onPointerCancel={drag}
            onLostPointerCapture={drag}
            onClick={(e) => {
                if (!e.detail) toggle();
            }}
        >
            {!compact && !cue && (
                <span className="absolute left-4 flex items-center gap-1 text-sm font-semibold text-orange-700 dark:text-orange-300">
                    Collapse <ChevronDown className="size-4" />
                </span>
            )}
            {cue ? (
                <span className="text-sm font-semibold text-orange-700 dark:text-orange-300">
                    {cue}
                </span>
            ) : (
                <span className="h-1.5 w-11 rounded-full bg-zinc-300 dark:bg-zinc-600" />
            )}
        </button>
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
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) dismiss();
            }}
        >
            <DialogContent
                onOpenAutoFocus={(e) => {
                    e.preventDefault();
                    (e.currentTarget as HTMLElement).focus();
                }}
                ref={sheet}
                closeDisabled={(busy && !line) || newerDraft}
                data-compact={compact}
                overlayClassName="bg-black/45 max-lg:backdrop-blur-sm"
                className="dish-sheet flex max-w-full flex-col gap-0 overflow-hidden rounded-t-[26px] rounded-b-none border-none bg-white p-0 wrap-anywhere sm:max-w-full lg:max-h-[92dvh] lg:max-w-[min(95vw,780px)] lg:rounded-3xl dark:bg-zinc-900 [&>button:last-child]:top-1 [&>button:last-child]:right-2 [&>button:last-child]:grid [&>button:last-child]:size-11 [&>button:last-child]:place-items-center"
            >
                <DrawerHandle
                    compact={compact}
                    disabled={adding}
                    toggle={() => setCompact(!compact)}
                    dismiss={dismiss}
                    blocked={blocked}
                />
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
            </DialogContent>
        </Dialog>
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

export default function BillOrders({
    bill,
    table,
    request,
    editGuests,
    guestEditor,
    close,
    children,
}: {
    bill?: number;
    table: string;
    request: OrderRequest;
    editGuests?: () => void;
    guestEditor?: ReactNode;
    close: () => void;
    children: ReactNode;
}) {
    const [orders, setOrders] = useState<Orders>();
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState<{
        operation: Operation;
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
    const [menu, setMenu] = useState(false);
    const ticket = useRef<HTMLElement>(null);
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
        ticket.current?.scrollIntoView({ block: 'nearest' });
        items.current?.scrollTo({ top: 0 });
    }
    function dismiss() {
        setDetail(undefined);
        setRejected(undefined);
    }
    async function apply(
        operation: Operation,
        id?: string,
        resumedOnline = false,
    ) {
        if (!bill || running.current) return;
        const controller = new AbortController();
        running.current = controller;
        if (operation.action !== 'view' && operation.action !== 'send')
            id ??= randomUuid();
        const payload = { bill, ...operation, operation: id };
        setBusy(true);
        setFailed(undefined);
        try {
            const next = await requestWithRetries(
                request,
                payload,
                controller.signal,
                () => setReconnecting(true),
                resumedOnline,
            );
            if (controller.signal.aborted) return;
            setOrders(next);
            if (next.issue || next.sent || next.alreadySent)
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
            if (!next.canOrder || next.sent || next.alreadySent) setMenu(false);
        } catch {
            if (controller.signal.aborted) return;
            setFailed({ operation, id });
            if (!detail) requestAnimationFrame(showTicket);
        } finally {
            if (running.current === controller) {
                running.current = null;
                setBusy(false);
                setReconnecting(false);
            }
        }
    }
    const retry = failed
        ? () => void apply(failed.operation, failed.id)
        : undefined;
    const load = useEffectEvent(() => void apply({ action: 'view' }));
    const editingGuests = !!guestEditor;
    useEffect(() => {
        ticket.current?.scrollIntoView({ block: 'nearest' });
    }, [bill, editingGuests]);
    useEffect(() => {
        if (bill) load();
        return () => {
            running.current?.abort();
            running.current = null;
        };
    }, [bill]);
    useEffect(() => {
        if (!failed || navigator.onLine) return;
        const resume = () => void apply(failed.operation, failed.id, true);
        window.addEventListener('online', resume);
        return () => window.removeEventListener('online', resume);
    }, [failed]);
    const notice = orders?.alreadySent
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
        <>
            {menu && orders && (
                <Catalog
                    orders={orders}
                    hidden={editingGuests}
                    back={() => {
                        setMenu(false);
                        window.scrollTo({ top: 0 });
                    }}
                    ticket={showTicket}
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
                    disabled={busy || !!conflict || !!failed}
                />
            )}
            <aside
                id="order-ticket"
                ref={ticket}
                aria-label="Ticket"
                className="flex min-w-0 flex-col gap-4 border-zinc-200 bg-white p-4 text-sm wrap-anywhere tabular-nums max-lg:mx-3 max-lg:mb-4 max-lg:rounded-[20px] max-lg:border max-md:scroll-mb-20 sm:p-6 lg:sticky lg:top-0 lg:h-[calc(100dvh-4.5625rem)] lg:min-h-96 lg:w-[clamp(348px,32%,475px)] lg:shrink-0 lg:self-start lg:border-l dark:border-zinc-800 dark:bg-zinc-900"
            >
                <header className="space-y-1">
                    <div className="flex items-center gap-2">
                        <h2 className="text-2xl font-bold tracking-tight">
                            Table {table}
                        </h2>
                        <span className="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800">
                            Open
                        </span>
                        {!guestEditor && (
                            <div className="ml-auto flex">
                                {!conflict && !failed && (
                                    <Button
                                        variant="ghost"
                                        className={icon}
                                        disabled={busy}
                                        aria-label="Refresh bill"
                                        onClick={() =>
                                            void apply({ action: 'view' })
                                        }
                                    >
                                        <RefreshCw />
                                    </Button>
                                )}
                                <Button
                                    variant="ghost"
                                    className={icon}
                                    aria-label="Close"
                                    disabled={busy}
                                    onClick={close}
                                >
                                    <X />
                                </Button>
                            </div>
                        )}
                    </div>
                    <div className="space-y-1 text-xs leading-relaxed text-muted-foreground">
                        {children}
                    </div>
                    {editGuests && !guestEditor && (
                        <Button
                            variant="ghost"
                            className="-ml-3 h-11 rounded-xl text-orange-700 dark:text-orange-400"
                            disabled={busy}
                            onClick={editGuests}
                        >
                            <UsersRound />
                            Update guest count
                        </Button>
                    )}
                </header>
                {guestEditor ? (
                    <div className="grid gap-4 border-t pt-4 lg:overflow-y-auto">
                        {guestEditor}
                    </div>
                ) : failed ? (
                    <div role="alert" className="grid gap-3">
                        {failed.operation.action === 'view'
                            ? 'Could not load the bill.'
                            : 'Could not confirm the change. You can safely retry.'}
                        <Button onClick={retry}>Retry</Button>
                    </div>
                ) : !orders ? (
                    <p role="status">Loading items…</p>
                ) : (
                    <>
                        <div
                            ref={items}
                            className="min-h-0 grow space-y-5 border-t pt-4 lg:overflow-y-auto"
                        >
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
                            {reconnecting && <p role="status">Reconnecting…</p>}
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
                                    {(orders.draft.length > 0 || menu) && (
                                        <fieldset
                                            disabled={busy}
                                            className="min-w-0 space-y-3"
                                        >
                                            <h3 className="font-semibold text-orange-800 dark:text-orange-300">
                                                Unsent · {orders.draft.length}
                                            </h3>
                                            {!orders.draft.length && (
                                                <p className="text-muted-foreground">
                                                    Select a product to start a
                                                    round.
                                                </p>
                                            )}
                                            {orders.draft.map((item) => (
                                                <DraftItem
                                                    key={item.id}
                                                    item={item}
                                                    canOrder={orders.canOrder}
                                                    edit={
                                                        menu
                                                            ? () => edit(item)
                                                            : undefined
                                                    }
                                                    apply={apply}
                                                />
                                            ))}
                                        </fieldset>
                                    )}
                                    {!menu &&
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
                        <footer className="grid gap-4 border-t pt-4">
                            {orders.total !== undefined && (
                                <strong className="flex flex-wrap justify-between gap-1 text-base">
                                    <span>Confirmed total</span>
                                    <span>
                                        {orders.currency} {orders.total}
                                    </span>
                                </strong>
                            )}
                            {orders.canOrder &&
                                !conflict &&
                                (menu ? (
                                    <Button
                                        className={primary}
                                        disabled={
                                            busy ||
                                            !orders.draft.length ||
                                            orders.draft.some(
                                                (item) => !item.available,
                                            )
                                        }
                                        onClick={() =>
                                            void apply({
                                                action: 'send',
                                                review: orders.review,
                                            })
                                        }
                                    >
                                        Send to preparation
                                        {orders.draft.length > 0 &&
                                            ` · ${subtotal(orders.draft)}`}
                                    </Button>
                                ) : (
                                    <Button
                                        className={primary}
                                        disabled={busy}
                                        onClick={() => {
                                            setMenu(true);
                                            window.scrollTo({ top: 0 });
                                        }}
                                    >
                                        <Plus />
                                        {orders.draft.length
                                            ? 'Continue order'
                                            : 'Add items'}
                                    </Button>
                                ))}
                        </footer>
                    </>
                )}
            </aside>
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
        </>
    );
}
