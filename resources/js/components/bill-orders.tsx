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
    type Dispatch,
    useRef,
    useState,
    type FocusEvent,
    type ReactNode,
} from 'react';
import GuardedActions, { GuardedList } from '@/components/guarded-actions';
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
import { useServiceFocus } from '@/hooks/use-service-focus';
import {
    type billActions,
    type BillState,
    type BillEvent,
    cancellationReasons,
    matchesVisit,
    offerKey,
    type BillAction,
    type CancellationForm,
    type Command,
    type Dish,
    type Line,
    type OrderRequest,
    type Orders,
    type Product,
    type RowActions,
    type Bill,
} from '@/lib/bill-state';
import { cn } from '@/lib/utils';
import { randomUuid } from '@/lib/uuid';

type RunningRequest = {
    controller: AbortController;
    canRetry: boolean;
    reading: boolean;
};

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
    apply,
    disabled,
}: {
    orders: Orders;
    hidden: boolean;
    filters: Filters;
    setFilters: (filters: Filters) => void;
    pick: (product: Product) => void;
    quick?: Map<number, BillAction>;
    apply: (choice: BillAction) => void;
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
                        data-service-focus="search"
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
                        data-service-focus="category"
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
            <GuardedList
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
                    const choice = quick?.get(p.id);
                    const offer = offerKey(p, orders.currency);
                    return (
                        <GuardedActions
                            key={p.id}
                            identity={offer}
                            guardOnMount={false}
                            className="contents"
                        >
                            <article
                                className={cn(
                                    'relative rounded-[20px] border border-zinc-200 bg-white shadow-xs hover:border-orange-400 dark:border-zinc-700 dark:bg-zinc-900',
                                    count &&
                                        'border-orange-600 ring-1 ring-orange-600',
                                )}
                            >
                                <button
                                    data-service-focus={`product:${offer}`}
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
                                                    categories.indexOf(
                                                        p.category,
                                                    ) % 4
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
                                    data-service-focus={choice?.id}
                                    disabled={!choice}
                                    onClick={() => choice && apply(choice)}
                                >
                                    <Plus className="size-5" />
                                </Button>
                            </article>
                        </GuardedActions>
                    );
                })}
            </GuardedList>
        </section>
    );
}

function DishDetail({
    table,
    updating,
    recovery,
    editor,
    dish,
    review,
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
    updating: boolean;
    recovery: ReactNode;
    editor: NonNullable<ReturnType<typeof billActions>['editor']>;
    dish: Dish;
    review?: () => void;
    reconnecting: boolean;
    setDish: (dish: Dish) => void;
    product?: Product;
    line?: Line;
    currency: string | null;
    busy: boolean;
    close: () => void;
    apply: (choice: BillAction) => void;
}) {
    const { retry, add } = editor;
    const failedEdit =
        retry?.intent.action === 'edit' ? retry.intent : undefined;
    const price = line?.unit_price ?? product!.price;
    const adding = updating || ((busy || !!retry) && !line);
    const newerDraft =
        failedEdit &&
        (dish.quantity !== failedEdit.quantity ||
            dish.note !== failedEdit.note);
    const pending = !busy && editor.save;
    function saveOnBlur(event: FocusEvent) {
        // Switching tabs blurs the field before the document is hidden. Only
        // moving focus within the page should accelerate the pending save.
        if (pending && event.relatedTarget) apply(pending);
    }
    const autosave = useEffectEvent((choice: BillAction) => apply(choice));
    useEffect(() => {
        if (!pending) return;
        const timer = window.setTimeout(() => autosave(pending), 500);
        return () => window.clearTimeout(timer);
    }, [pending]);
    const saving = busy || !!pending;
    function actionLabel() {
        if (updating) return recovery ? 'Last known' : 'Updating…';
        if (reconnecting) return 'Reconnecting…';
        if (retry) return retry.label;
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
                        data-service-focus={`note:${editor.id}`}
                        disabled={adding}
                        onBlur={saveOnBlur}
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
                {recovery}
                {!updating && (review || retry) && (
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
                        data-service-focus={`decrease:${editor.id}`}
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
                        data-service-focus={`quantity:${editor.id}`}
                        disabled={adding}
                        onBlur={saveOnBlur}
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
                        data-service-focus={`increase:${editor.id}`}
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
                <GuardedActions
                    identity={editor.id}
                    content={JSON.stringify(dish)}
                    busy={saving}
                    className="contents"
                >
                    <Button
                        data-service-focus={`accept:${editor.id}`}
                        className={cn(
                            primary,
                            'grow basis-52 max-lg:rounded-full lg:max-w-80',
                        )}
                        disabled={!retry && !dish.quantity}
                        onClick={() => {
                            if (retry) return apply(retry);
                            if (review) return review();
                            if (add) return apply(add);
                            dismiss();
                        }}
                    >
                        {actionLabel()}
                        {!review &&
                            !retry &&
                            !reconnecting &&
                            dish.quantity > 0 &&
                            ` · ${subtotal([{ unit_price: price, quantity: dish.quantity }])}`}
                    </Button>
                </GuardedActions>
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
                        data-service-focus={`edit:${line.id}:${line.version}`}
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
    notice,
    canOrder,
    actions,
    edit,
    apply,
}: {
    item: Line;
    notice: ReactNode;
    canOrder: boolean;
    actions?: RowActions;
    edit: () => void;
    apply: (choice: BillAction) => void;
}) {
    return (
        <div className="space-y-2 border-b border-dashed pb-3">
            {notice}
            <GuardedActions
                identity={String(item.id)}
                content={String(item.version)}
                guardOnMount={false}
                className="min-w-0 space-y-2"
            >
                <Item line={item} edit={actions && edit} />
                {canOrder && !item.available && (
                    <p className="text-red-600">Unavailable</p>
                )}
                {actions && (
                    <div className="flex items-center gap-2">
                        <Button
                            variant="outline"
                            className={icon}
                            disabled={!actions.decrease}
                            data-service-focus={`decrease:${item.id}:${item.version}`}
                            aria-label={`Decrease ${item.name}`}
                            onClick={() =>
                                actions.decrease && apply(actions.decrease)
                            }
                        >
                            <Minus />
                        </Button>
                        <span className="min-w-6 text-center font-semibold">
                            {item.quantity}
                        </span>
                        <Button
                            variant="outline"
                            className={icon}
                            disabled={!actions.increase}
                            data-service-focus={`increase:${item.id}:${item.version}`}
                            aria-label={`Increase ${item.name}`}
                            onClick={() =>
                                actions.increase && apply(actions.increase)
                            }
                        >
                            <Plus />
                        </Button>
                        <Button
                            variant="ghost"
                            className={cn(icon, 'ml-auto')}
                            data-service-focus={actions.remove.id}
                            aria-label={`Remove ${item.name}`}
                            onClick={() => apply(actions.remove)}
                        >
                            <Trash2 />
                        </Button>
                    </div>
                )}
            </GuardedActions>
        </div>
    );
}

function ActionButton({
    choice,
    apply,
    orders,
}: {
    choice: BillAction;
    apply: (choice: BillAction) => void;
    orders?: Orders;
}) {
    const { action } = choice.intent;
    const reviewing = orders && action === 'review-bill';
    const cancel = reviewing && orders.cancellationReview;
    const destructive = cancel || action === 'discard' || action === 'remove';
    const outline = destructive || (reviewing && orders.draft.length);
    const props = {
        'data-service-focus': choice.id,
        disabled: choice.disabled,
        className: cn(
            outline ? 'h-auto min-h-12 rounded-2xl whitespace-normal' : primary,
            destructive &&
                'text-red-800 hover:text-red-900 dark:text-red-300 dark:hover:text-red-200',
        ),
        variant: outline ? ('outline' as const) : ('default' as const),
    };
    const label = (
        <>
            {reviewing && (cancel ? <CircleX /> : <ReceiptText />)}
            {(action === 'discard' || action === 'remove') && <Trash2 />}
            {choice.label}
            {orders && action === 'send' && ` · ${subtotal(orders.draft)}`}
        </>
    );
    const choose = () => apply(choice);
    return choice.hold ? (
        <HoldButton {...props} duration={choice.hold} onConfirm={choose}>
            {label}
        </HoldButton>
    ) : (
        <Button {...props} onClick={choose}>
            {label}
        </Button>
    );
}

function CancellationReview({
    decision,
    draft,
    form,
    change,
    rejected,
    busy,
    apply,
    back,
    children,
}: {
    decision: NonNullable<ReturnType<typeof billActions>['cancellation']>;
    draft: Line[];
    form: CancellationForm;
    change: (form: CancellationForm) => void;
    rejected: boolean;
    busy: boolean;
    apply: (choice: BillAction) => void;
    back: () => void;
    children: ReactNode;
}) {
    const { reason, note } = form;
    const { error, choice } = decision;
    const other = reason === 'other';
    const noteInput = useRef<HTMLInputElement>(null);
    const attention = useRef('');
    useLayoutEffect(() => {
        const event = other ? JSON.stringify([error, rejected]) : '';
        if (event === attention.current) return;
        attention.current = event;
        if (rejected && error)
            noteInput.current?.focus({ preventScroll: true });
        noteInput.current?.scrollIntoView({ block: 'nearest' });
    }, [other, error, rejected]);
    return (
        <>
            <div className="min-h-0 grow space-y-4 overflow-y-auto overscroll-contain border-t py-3">
                <div className="space-y-1">
                    <h3 className="text-lg font-bold">Cancel bill?</h3>
                    <fieldset
                        disabled={busy}
                        className="min-w-0 space-y-1 text-muted-foreground"
                    >
                        {children}
                    </fieldset>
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
                                data-service-focus={`${decision.id}:${value}`}
                                value={value}
                                required
                                checked={reason === value}
                                onChange={() => change({ reason: value, note })}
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
                            data-service-focus={`${decision.id}:note`}
                            className="h-11 scroll-mb-3 rounded-xl focus-visible:ring-inset"
                            value={note}
                            required
                            maxLength={1000}
                            aria-invalid={!!error}
                            aria-describedby={
                                error ? 'cancellation-error' : undefined
                            }
                            readOnly={busy}
                            onChange={(event) =>
                                change({ reason, note: event.target.value })
                            }
                        />
                    </div>
                )}
            </div>
            <GuardedActions
                identity={decision.id}
                content={JSON.stringify([reason, note])}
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
                    duration={choice?.hold}
                    data-service-focus={decision.id}
                    className="rounded-2xl bg-red-700 font-semibold text-white hover:bg-red-800"
                    disabled={!choice}
                    onConfirm={() => choice && apply(choice)}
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
    state,
    dispatch,
    actions,
    inactive,
    visit,
    canViewDetails,
    bill,
    table,
    request: transport,
    seatingPending,
    editGuests,
    close,
    children,
}: {
    state: BillState;
    dispatch: Dispatch<BillEvent>;
    actions: ReturnType<typeof billActions>;
    inactive: boolean;
    visit: Bill;
    canViewDetails: boolean;
    bill: number;
    table: string;
    request: OrderRequest | undefined;
    seatingPending: boolean;
    editGuests?: () => void;
    close: (cancelled?: boolean) => void;
    children: ReactNode;
}) {
    const { guests } = visit;
    const paused = !transport;
    const request = seatingPending ? undefined : transport;
    const { snapshot, order, proposal, filters, panel, invalidCancellation } =
        state;
    const {
        decision,
        layer,
        displayable,
        stale,
        task,
        recovery,
        reconnect,
        permits,
        issue,
        reviewChanges,
        confirming,
        cancellation,
        original,
        saved,
        product,
        conflict,
        editor,
        menuGuard,
        footer,
        footerId,
    } = actions;
    const authorized = useRef<typeof permits | null>(null);
    useLayoutEffect(() => {
        authorized.current = request ? permits : null;
        return () => {
            authorized.current = null;
        };
    }, [permits, request]);
    useLayoutEffect(() => {
        if (
            snapshot &&
            (snapshot.verifiedThrough.seatingVersion < visit.seatingVersion ||
                (state.review && snapshot.orders.tableName !== table))
        )
            dispatch({ type: 'floor-advanced', visit, table });
    }, [dispatch, snapshot, visit, table, state.review]);
    const orders = snapshot?.orders;
    const updating = paused || stale;
    const busy = !request || (!!task && task.status !== 'failed');
    const reconnecting = task?.status === 'reconnecting';
    const failed = recovery && task?.command;
    const cancellationReview = orders?.cancellationReview;
    const { receipt } = state;
    const items = useRef<HTMLDivElement>(null);
    const running = useRef<RunningRequest | null>(null);
    useLayoutEffect(() => {
        if (!paused) return;
        if (running.current?.reading) {
            running.current.controller.abort();
            running.current = null;
        }
        dispatch({ type: 'suspend' });
    }, [dispatch, paused]);
    useLayoutEffect(() => {
        // Wait for the receipt, but never repeat a write across a payment pause.
        if ((stale || !request) && running.current)
            running.current.canRetry = false;
    }, [stale, request]);
    useLayoutEffect(() => {
        if (visit.canOrder || visit.awaitingPayment) return;
        if (order && order.status !== 'failed') {
            running.current?.controller.abort();
            running.current = null;
        }
        dispatch({ type: 'ordering-revoked' });
    }, [visit.canOrder, visit.awaitingPayment, order]);
    // The editor and the comparison are two views of the same local proposal.
    const detail = proposal?.kind !== 'remove' ? proposal : undefined;
    const adding = detail?.kind === 'add' ? detail.product : undefined;
    const missing = layer?.kind === 'missing';
    const work = layer?.kind === 'work' ? layer : undefined;
    function edit(line: Line) {
        dispatch({
            type: 'propose',
            proposal: {
                kind: 'edit',
                line,
                dish: { quantity: line.quantity, note: line.note },
            },
        });
    }
    function showTicket() {
        dispatch({ type: 'show', panel: 'ticket' });
    }
    useLayoutEffect(() => {
        if (panel !== 'ticket') return;
        items.current?.parentElement?.scrollTo({ top: 0 });
        items.current?.scrollTo({ top: 0 });
    }, [panel]);
    const receiptNotice = useRef<HTMLParagraphElement>(null);
    const problem = useRef<HTMLHeadingElement>(null);
    const instructions = useRef<HTMLHeadingElement>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const focus = useServiceFocus(paused || stale, heading);
    const revealed = useRef<string | typeof receipt>(undefined);
    // Give a newly required decision priority over the previous focus target.
    useLayoutEffect(() => {
        if (!request || (stale && !recovery)) return;
        const target =
            editor && !stale
                ? null
                : (problem.current ??
                  (issue && receiptNotice.current) ??
                  instructions.current ??
                  receiptNotice.current);
        const decision =
            recovery?.id ??
            conflict?.id ??
            (reviewChanges
                ? footerId
                : instructions.current
                  ? (orders?.checkoutReview ?? 'paused')
                  : receipt);
        if (target && decision !== revealed.current) {
            revealed.current = decision;
            // Keep the receipt and its next instruction together, with focus
            // on the decision rather than the preceding success message.
            const start =
                target === instructions.current
                    ? (receiptNotice.current ?? target)
                    : target;
            start.scrollIntoView({ block: 'start' });
            if (document.activeElement === document.body)
                target.focus({ preventScroll: true });
        }
        if (!target && !editor) revealed.current = undefined;
    }, [
        request,
        stale,
        recovery,
        conflict,
        editor,
        reviewChanges,
        footerId,
        orders,
        issue,
        receipt,
        panel,
        confirming,
    ]);
    function dismiss() {
        dispatch({ type: missing ? 'acknowledge-missing' : 'dismiss' });
    }
    function apply(choice: BillAction, automatic = false) {
        if (
            document.hidden ||
            document.body.inert ||
            running.current ||
            !authorized.current?.(choice)
        )
            return;
        const { intent } = choice;
        const command: Command =
            !('operation' in intent) &&
            ('line' in intent || intent.action === 'add')
                ? { ...intent, operation: randomUuid() }
                : intent;
        void run(command, automatic);
    }
    async function run(command: Command, automatic: boolean) {
        if (!request) return;
        const reading =
            command.action === 'review-bill' || command.action === 'view';
        const active = {
            controller: new AbortController(),
            canRetry: true,
            reading,
        };
        running.current = active;
        const operation = reading ? { action: 'view' as const } : command;
        dispatch({ type: 'sending', command });
        try {
            const response = await requestWithRetries(
                request,
                { bill, ...operation },
                active,
                () => dispatch({ type: 'reconnecting', command }),
                automatic,
            );
            if ('cancelled' in response) return close(true);
            if (active.controller.signal.aborted) return;
            const { issue, sent, alreadySent, warnings, ...next } = response;
            // A read that cannot even satisfy its starting visit needs a manual
            // retry. A newer floor arriving in flight is checked during render.
            if (
                operation.action === 'view' &&
                next.seatingVersion <= visit.seatingVersion &&
                !matchesVisit(next, visit)
            )
                throw new Error('Stale bill read');
            dispatch({
                type: 'received',
                command,
                generation: state.generation,
                orders: next,
                canViewDetails,
                receipt: {
                    issue,
                    sent,
                    alreadySent,
                    warnings,
                },
                refresh: stale,
            });
        } catch (error) {
            if (active.controller.signal.aborted) return;
            if (
                command.action === 'cancel' &&
                error instanceof Response &&
                error.status === 422
            )
                dispatch({ type: 'invalid-cancellation', command });
            else dispatch({ type: 'failed', command });
        } finally {
            if (running.current === active) running.current = null;
        }
    }
    const load = useEffectEvent(() => {
        if (decision.kind === 'read') apply(decision.choice, !!snapshot);
    });
    const catalog =
        orders?.canOrder && panel === 'menu' && (work || editor || missing);
    const backToMenu =
        !stale && !catalog && orders?.canOrder && !failed && !reviewChanges;
    function showMenu() {
        dispatch({ type: 'show', panel: 'menu' });
    }
    useEffect(() => {
        return () => {
            running.current?.controller.abort();
            running.current = null;
        };
    }, [bill]);
    // A guest save or an access check can reserve the transport. Re-evaluate
    // the current visit when it returns instead of queueing stale reads.
    const needsRead = decision.kind === 'read' && !decision.failed && !busy;
    useEffect(() => {
        if (needsRead) load();
    }, [needsRead]);
    const resume = useEffectEvent(() => {
        if (reconnect && recovery) apply(recovery, true);
    });
    useEffect(() => {
        if (!reconnect || navigator.onLine) return;
        window.addEventListener('online', resume);
        return () => window.removeEventListener('online', resume);
    }, [reconnect]);
    const changedRound = issue === 'changed';
    const message =
        issue === 'bill-changed'
            ? cancellationReview
                ? 'This bill changed. Review the table name, guest count and unsent items before continuing.'
                : 'This bill changed. Review the current total and items before continuing.'
            : receipt.alreadySent
              ? `Round ${receipt.alreadySent} was already sent.`
              : receipt.sent
                ? `Round ${receipt.sent} sent.`
                : changedRound
                  ? 'The round changed on another device. Review the updated items and send again.'
                  : issue === 'gone'
                    ? 'This item was removed or sent on another device.'
                    : issue === 'unavailable'
                      ? 'An item is unavailable. Nothing was submitted.'
                      : '';
    const notice = message && (
        <p
            key={changedRound ? orders?.review : undefined}
            ref={receiptNotice}
            tabIndex={-1}
            role={changedRound ? 'alert' : 'status'}
            className="scroll-mt-3 rounded-xl bg-orange-50 p-3 text-orange-950"
        >
            {message} {!orders?.rounds && receipt.warnings?.join(' ')}
        </p>
    );
    const failure = recovery && (
        <div role="alert" className="grid gap-3">
            <h3 ref={problem} tabIndex={-1}>
                {failed?.action === 'cancel'
                    ? 'Could not confirm cancellation. Check the bill before trying again.'
                    : failed?.action === 'view' ||
                        failed?.action === 'review-bill'
                      ? 'Could not load the bill.'
                      : 'Could not confirm the change. You can safely retry.'}
            </h3>
            <GuardedActions
                identity={recovery.id}
                busy={busy}
                className="grid min-w-0"
            >
                <ActionButton choice={recovery} apply={apply} />
            </GuardedActions>
        </div>
    );
    const header = (
        <header className="flex items-center gap-2 px-3 py-1 md:px-5">
            <Button
                variant="ghost"
                disabled={
                    (busy &&
                        (!updating ||
                            seatingPending ||
                            !!state.order ||
                            !!state.transition)) ||
                    (backToMenu && !!conflict)
                }
                className="-ml-2 h-11 rounded-full px-2 text-orange-700 dark:text-orange-400"
                aria-label={backToMenu ? 'Back to menu' : 'Tables'}
                onClick={backToMenu ? showMenu : () => close()}
            >
                <ArrowLeft />
                {backToMenu ? 'Menu' : 'Tables'}
            </Button>
            <div className="ml-auto flex min-w-0 items-baseline gap-x-2">
                <h2
                    ref={heading}
                    tabIndex={-1}
                    className="max-h-[3lh] overflow-y-auto text-right text-lg leading-tight font-bold tracking-tight wrap-anywhere"
                >
                    Table {table}
                </h2>
                {catalog && (
                    <span className="shrink-0 text-sm text-muted-foreground">
                        {guests} {guests === 1 ? 'guest' : 'guests'}
                    </span>
                )}
            </div>
            {updating && displayable ? (
                <span
                    role="status"
                    className="shrink-0 text-xs font-medium text-amber-800 dark:text-amber-300"
                >
                    {failure ? 'Last known' : 'Updating…'}
                </span>
            ) : (
                !stale &&
                work?.refresh && (
                    <Button
                        variant="ghost"
                        className={icon}
                        disabled={busy}
                        aria-label="Refresh bill"
                        data-service-focus={work.refresh.id}
                        onClick={() => work.refresh && apply(work.refresh)}
                    >
                        <RefreshCw />
                    </Button>
                )
            )}
        </header>
    );
    const workspace = (
        <>
            <GuardedActions className="contents" busy={updating} {...menuGuard}>
                {orders?.canOrder && (
                    <Catalog
                        orders={orders}
                        hidden={!catalog}
                        filters={filters}
                        setFilters={(filters) =>
                            dispatch({ type: 'filter', filters })
                        }
                        pick={(product) =>
                            dispatch({
                                type: 'propose',
                                proposal: {
                                    kind: 'add',
                                    product,
                                    dish: { quantity: 1, note: null },
                                },
                            })
                        }
                        quick={work?.quick}
                        apply={apply}
                        disabled={busy}
                    />
                )}
                {catalog && orders && (
                    <div className="border-t px-3 py-2 pb-[max(8px,env(safe-area-inset-bottom))]">
                        <Button
                            data-service-focus="ticket"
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
                    {!stale && !editor && failure ? (
                        failure
                    ) : task?.command.action === 'review-bill' ? (
                        <p role="status">Checking total and unsent items…</p>
                    ) : !orders ? (
                        <p role="status">Loading items…</p>
                    ) : cancellation ? (
                        <CancellationReview
                            decision={cancellation}
                            draft={orders.draft}
                            form={state.cancellation}
                            change={(form) =>
                                dispatch({ type: 'change-cancellation', form })
                            }
                            rejected={!!invalidCancellation}
                            busy={busy}
                            apply={apply}
                            back={showTicket}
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
                                    <fieldset
                                        disabled={busy}
                                        className="min-w-0 space-y-1 pb-2"
                                    >
                                        <strong>Table {table}</strong>
                                        {children}
                                        {editGuests &&
                                            !orders.awaitingPayment &&
                                            !reviewChanges &&
                                            !confirming && (
                                                <Button
                                                    variant="ghost"
                                                    className="-ml-3 h-11 text-orange-700 dark:text-orange-400"
                                                    onClick={editGuests}
                                                >
                                                    <Pencil />
                                                    Update guest count
                                                </Button>
                                            )}
                                    </fieldset>
                                </details>
                                {receipt.changedLine === undefined && notice}
                                {reconnecting && (
                                    <p role="status">Reconnecting…</p>
                                )}
                                {(orders.awaitingPayment || confirming) && (
                                    <div
                                        role="status"
                                        className="space-y-1 rounded-2xl bg-amber-50 p-4 text-amber-950 dark:bg-amber-950 dark:text-amber-100"
                                    >
                                        <h3
                                            ref={instructions}
                                            tabIndex={-1}
                                            className="scroll-mt-5 text-base font-bold"
                                        >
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
                                    <div
                                        role="alert"
                                        className="grid min-w-0 gap-3 rounded-2xl border border-amber-400 p-4"
                                    >
                                        <h3
                                            ref={problem}
                                            tabIndex={-1}
                                            className="scroll-mt-5 font-bold"
                                        >
                                            {receipt.issue === 'conflict'
                                                ? `${saved.name} changed on another device`
                                                : `Review changes to ${saved.name}`}
                                        </h3>
                                        <p>
                                            Saved: {saved.quantity} ·{' '}
                                            {saved.note || 'No note'}
                                        </p>
                                        <p>
                                            Proposed:{' '}
                                            {conflict.intent.action === 'edit'
                                                ? `${conflict.intent.quantity} · ${conflict.intent.note || 'No note'}`
                                                : 'Remove item'}
                                        </p>
                                        <GuardedActions
                                            identity={conflict.id}
                                            busy={busy}
                                            className="grid min-w-0 gap-3"
                                        >
                                            <Button
                                                variant="outline"
                                                className="h-11 rounded-xl"
                                                onClick={dismiss}
                                            >
                                                Keep saved
                                            </Button>
                                            <ActionButton
                                                choice={conflict}
                                                apply={apply}
                                            />
                                        </GuardedActions>
                                    </div>
                                ) : (
                                    <>
                                        {(orders.draft.length > 0 ||
                                            (orders.canOrder &&
                                                !confirming)) && (
                                            <GuardedList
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
                                                        notice={
                                                            receipt.changedLine ===
                                                                item.id &&
                                                            notice
                                                        }
                                                        canOrder={
                                                            orders.canOrder
                                                        }
                                                        actions={work?.rows.get(
                                                            item.id,
                                                        )}
                                                        edit={() => edit(item)}
                                                        apply={apply}
                                                    />
                                                ))}
                                            </GuardedList>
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
                                    identity={footerId}
                                    busy={busy || updating}
                                >
                                    {orders.total !== undefined && (
                                        <strong className="flex flex-wrap justify-between gap-1 text-base">
                                            <span>
                                                {updating
                                                    ? 'Last known total'
                                                    : 'Confirmed total'}
                                            </span>
                                            <span>
                                                {orders.currency} {orders.total}
                                            </span>
                                        </strong>
                                    )}
                                    {footer.map((choice) => (
                                        <ActionButton
                                            key={choice.id}
                                            choice={choice}
                                            apply={apply}
                                            orders={orders}
                                        />
                                    ))}
                                    {confirming && (
                                        <Button
                                            variant="ghost"
                                            className="h-11 rounded-2xl"
                                            onClick={showTicket}
                                        >
                                            Back to order
                                        </Button>
                                    )}
                                </GuardedActions>
                            </footer>
                        </>
                    )}
                </aside>
            )}
            {detail && missing && (
                <Dialog open onOpenChange={dismiss}>
                    <DialogContent className="max-h-[90dvh] overflow-auto rounded-2xl p-5 wrap-anywhere sm:max-w-sm">
                        <DialogTitle className="pr-6 leading-snug">
                            Table {table} ·{' '}
                            {detail.dish.quantity > 0 &&
                                `${detail.dish.quantity} × `}
                            {original?.name ?? adding?.name}
                        </DialogTitle>
                        <DialogDescription role="alert">
                            {original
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
            {orders && detail && editor && (
                <DishDetail
                    table={table}
                    updating={updating}
                    recovery={stale && failure}
                    editor={editor}
                    dish={detail.dish}
                    reconnecting={reconnecting}
                    review={
                        editor.review
                            ? () => dispatch({ type: 'review-change' })
                            : undefined
                    }
                    setDish={(dish) => dispatch({ type: 'change-dish', dish })}
                    product={product}
                    line={saved}
                    currency={orders.currency}
                    busy={busy || stale}
                    close={dismiss}
                    apply={apply}
                />
            )}
        </>
    );
    return (
        <section
            {...focus}
            data-workspace
            className="mx-auto flex min-h-0 w-full max-w-[1440px] flex-1 flex-col bg-white dark:bg-zinc-900"
        >
            {header}
            {stale && (!displayable || (failure && !editor)) && (
                <div className="px-3 text-sm md:px-5">
                    {failure ?? <p role="status">Loading items…</p>}
                </div>
            )}
            {(!stale || displayable) && (
                <fieldset className="contents" disabled={updating}>
                    {workspace}
                </fieldset>
            )}
        </section>
    );
}
