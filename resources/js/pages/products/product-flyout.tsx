import { router, useForm, usePage, useRemember } from '@inertiajs/react';
import { Check, ChevronDown, ExternalLink, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { edit, publish, update } from '@/routes/products';
import PriceField, { type Currency } from './price-field';
import PreparationField from './preparation-field';
import ProductStatus from './product-status';
import type { CatalogProduct, Category, ProductValues } from './types';

function values(product: CatalogProduct, currency: Currency): ProductValues {
    return {
        name: product.name,
        category_id: String(product.category_id ?? ''),
        price: product.price ?? '',
        requires_preparation: product.requires_preparation,
        currency: currency?.code ?? null,
        description: product.description ?? '',
    };
}

export default function ProductFlyout({
    rememberKey,
    product,
    currency,
    categories,
    restaurant,
    onClose,
    onCloseAutoFocus,
}: {
    rememberKey: string;
    product: CatalogProduct;
    currency: Currency;
    categories: Category[];
    restaurant: string;
    onClose: () => void;
    onCloseAutoFocus: (event: Event) => void;
}) {
    const binding = usePage().props.dashboard!.binding;
    const form = useForm(rememberKey, values(product, currency));
    const [baselineRevision, setBaselineRevision] = useRemember(
        product.draftRevision,
        `${rememberKey}:revision`,
    );
    const [view, setView] = useState<'edit' | 'published'>('edit');
    const [saveAction, setSaveAction] = useState('save');
    const [action, setAction] = useState<'save' | 'both' | 'publish' | null>(
        null,
    );
    const [leave, setLeave] = useState<string | null>(null);
    const [message, setMessage] = useState('');
    const [publicationError, setPublicationError] = useRemember(
        '',
        `${rememberKey}:publicationError`,
    );
    const allowNavigation = useRef(false);
    const dialogReturnFocus = useRef<HTMLElement | null>(null);
    const sheet = useRef<HTMLDivElement | null>(null);
    const needsPublication = product.status !== 'Published';
    const busy = form.processing;

    useEffect(() => {
        if (
            !busy &&
            !publicationError &&
            product.draftRevision !== baselineRevision
        ) {
            const saved = values(product, currency);
            form.setData(saved);
            form.setDefaults(saved);
            setBaselineRevision(product.draftRevision);
            setSaveAction('save');
            if (Object.keys(form.errors).length) {
                setMessage(
                    'Saved in the catalog, but not published. Complete the highlighted fields and try again.',
                );
            }
        }
    }, [product, currency, baselineRevision, busy, publicationError, form]);

    useEffect(() => {
        if (!form.isDirty) return;
        const warn = (event: BeforeUnloadEvent) => {
            if (!document.body.inert) event.preventDefault();
        };
        window.addEventListener('beforeunload', warn);
        const remove = router.on('before', (event) => {
            if (
                event.detail.visit.method === 'get' &&
                !busy &&
                !allowNavigation.current
            ) {
                event.preventDefault();
                setLeave(event.detail.visit.url.href);
            }
        });
        return () => {
            window.removeEventListener('beforeunload', warn);
            remove();
        };
    }, [form.isDirty, busy]);

    function change(field: keyof ProductValues, value: string) {
        form.setData(field, value);
        form.clearErrors(field);
        setMessage('');
    }

    function close() {
        if (busy) return;
        if (form.isDirty) setLeave('close');
        else onClose();
    }

    function navigate(destination: string) {
        allowNavigation.current = true;
        onClose();
        if (destination !== 'close') router.visit(destination);
    }

    function submit(kind: 'save' | 'both' | 'publish', destination?: string) {
        if (busy) return;
        setPublicationError('');
        setMessage('');
        form.transform(() => ({
            ...form.data,
            return_to: 'catalog',
            reviewed_draft: baselineRevision,
            save_and_publish: kind === 'both',
        }));
        form.submit(
            kind === 'publish'
                ? publish([restaurant, product.id])
                : update([restaurant, product.id]),
            {
                headers: { 'X-Dashboard-Context': binding },
                preserveScroll: true,
                onStart: () => setAction(kind),
                onSuccess: () => {
                    setSaveAction('save');
                    setLeave(null);
                    setMessage(
                        kind === 'save'
                            ? 'Saved in the catalog. Public menus are unchanged.'
                            : 'Published. Active branch menus now show this version.',
                    );
                    if (kind !== 'save') {
                        sheet.current
                            ?.querySelector<HTMLButtonElement>(
                                'nav button[aria-pressed="true"]',
                            )
                            ?.focus();
                    }
                    if (destination) navigate(destination);
                },
                onError: (errors) => {
                    setLeave(null);
                    setView('edit');
                    setPublicationError(
                        errors.publication ?? errors.reviewed_draft ?? '',
                    );
                },
                onFinish: () => setAction(null),
            },
        );
    }

    function rememberDialogFocus() {
        dialogReturnFocus.current =
            document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;
    }

    function restoreDialogFocus(event: Event) {
        event.preventDefault();
        const target = dialogReturnFocus.current;
        if (target?.isConnected && !target.matches(':disabled')) {
            target.focus();
        } else {
            sheet.current
                ?.querySelector<HTMLButtonElement>(
                    'nav button[aria-pressed="true"]',
                )
                ?.focus();
        }
    }

    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open && !leave) close();
            }}
        >
            <SheetContent
                ref={sheet}
                className="h-dvh w-full gap-0 bg-card p-0 sm:max-w-[520px]"
                overlayClassName="bg-black/30"
                showCloseButton={false}
                onCloseAutoFocus={onCloseAutoFocus}
            >
                <form
                    className="flex min-h-0 flex-1 flex-col"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!busy) {
                            submit(saveAction === 'both' ? 'both' : 'save');
                        }
                    }}
                >
                    <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                        <header className="relative border-b px-5 pt-6 pb-5 sm:px-7">
                            <SheetTitle className="pr-12 text-2xl leading-tight tracking-tight break-words">
                                {product.name}
                            </SheetTitle>
                            <SheetClose asChild>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    disabled={busy}
                                    className="absolute top-3 right-3 size-11"
                                    aria-label="Close"
                                >
                                    <X aria-hidden="true" />
                                </Button>
                            </SheetClose>
                            <SheetDescription className="sr-only">
                                Quick context and essential edits. Use the full
                                product editor for all product information.
                            </SheetDescription>
                            <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                                <ProductStatus status={product.status} />
                                <Button
                                    type="button"
                                    variant="link"
                                    disabled={busy}
                                    className="h-auto min-h-9 p-0 text-xs"
                                    onClick={() => {
                                        const destination = edit.url([
                                            restaurant,
                                            product.id,
                                        ]);
                                        if (form.isDirty) setLeave(destination);
                                        else navigate(destination);
                                    }}
                                >
                                    Full product editor
                                    <ExternalLink
                                        aria-hidden="true"
                                        className="size-3"
                                    />
                                </Button>
                            </div>
                        </header>
                        <nav
                            className="grid shrink-0 grid-cols-2 gap-2 border-b px-5 py-2 sm:px-7"
                            aria-label="Product view"
                        >
                            <Button
                                type="button"
                                variant={
                                    view === 'edit' ? 'secondary' : 'ghost'
                                }
                                aria-pressed={view === 'edit'}
                                className={
                                    view === 'edit'
                                        ? 'min-h-11 bg-secondary/50 text-primary'
                                        : 'min-h-11'
                                }
                                onClick={() => setView('edit')}
                            >
                                Quick edit
                            </Button>
                            <Button
                                type="button"
                                variant={
                                    view === 'published' ? 'secondary' : 'ghost'
                                }
                                aria-pressed={view === 'published'}
                                className={
                                    view === 'published'
                                        ? 'min-h-11 bg-secondary/50 text-primary'
                                        : 'min-h-11'
                                }
                                onClick={() => setView('published')}
                            >
                                Published · read only
                            </Button>
                        </nav>
                        <div className="px-5 py-6 sm:px-7">
                            {message && (
                                <p
                                    role="status"
                                    className="mb-5 rounded-md border bg-secondary/25 p-3 text-sm"
                                >
                                    {message}
                                </p>
                            )}
                            {publicationError && (
                                <div
                                    role="alert"
                                    className="mb-5 space-y-2 rounded-md border border-primary/40 p-3 text-sm"
                                >
                                    <p>{publicationError}</p>
                                    <p>
                                        Your inputs remain here. Load the latest
                                        saved version before trying again.
                                    </p>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="h-auto min-h-11 whitespace-normal"
                                        onClick={() => {
                                            const saved = values(
                                                product,
                                                currency,
                                            );
                                            form.setData(saved);
                                            form.setDefaults(saved);
                                            form.clearErrors();
                                            setBaselineRevision(
                                                product.draftRevision,
                                            );
                                            setPublicationError('');
                                        }}
                                    >
                                        Discard edits & load latest
                                    </Button>
                                </div>
                            )}
                            {view === 'edit' ? (
                                <section
                                    className="space-y-5"
                                    aria-label="Quick edit fields"
                                >
                                    <div>
                                        <h2 className="font-semibold">
                                            Quick edit
                                        </h2>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            The essentials for everyday catalog
                                            changes.
                                        </p>
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="brief-name">
                                            Product name
                                        </Label>
                                        <Input
                                            id="brief-name"
                                            aria-invalid={Boolean(
                                                form.errors.name,
                                            )}
                                            aria-describedby="brief-name-error"
                                            required
                                            maxLength={255}
                                            value={form.data.name}
                                            readOnly={busy}
                                            onChange={(event) =>
                                                change(
                                                    'name',
                                                    event.target.value,
                                                )
                                            }
                                            className="min-h-11"
                                        />
                                        <InputError
                                            id="brief-name-error"
                                            message={form.errors.name}
                                        />
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid content-start gap-2">
                                            <Label htmlFor="brief-category">
                                                Category
                                            </Label>
                                            <select
                                                id="brief-category"
                                                aria-invalid={Boolean(
                                                    form.errors.category_id,
                                                )}
                                                aria-describedby="brief-category-error"
                                                disabled={busy}
                                                className="h-11 min-w-0 rounded-md border border-input bg-card px-3 text-base shadow-xs focus-visible:outline-2 focus-visible:outline-ring md:text-sm"
                                                value={form.data.category_id}
                                                onChange={(event) =>
                                                    change(
                                                        'category_id',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    No category
                                                </option>
                                                {categories.map((category) => (
                                                    <option
                                                        key={category.id}
                                                        value={category.id}
                                                    >
                                                        {category.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                id="brief-category-error"
                                                message={
                                                    form.errors.category_id
                                                }
                                            />
                                        </div>
                                        <PriceField
                                            label="Saved price"
                                            restaurant={restaurant}
                                            currency={currency}
                                            busy={busy}
                                            price={form.data.price}
                                            enteredCurrency={form.data.currency}
                                            error={form.errors.price}
                                            onChange={(price) => {
                                                form.setData({
                                                    ...form.data,
                                                    price,
                                                    currency:
                                                        currency?.code ?? null,
                                                });
                                                form.clearErrors('price');
                                                setMessage('');
                                            }}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <PreparationField
                                            checked={
                                                form.data.requires_preparation
                                            }
                                            disabled={busy}
                                            onChange={(value) => {
                                                form.setData(
                                                    'requires_preparation',
                                                    value,
                                                );
                                                setMessage('');
                                            }}
                                        />
                                        <Label htmlFor="brief-description">
                                            Description (optional)
                                        </Label>
                                        <textarea
                                            id="brief-description"
                                            rows={4}
                                            readOnly={busy}
                                            value={form.data.description}
                                            onChange={(event) =>
                                                change(
                                                    'description',
                                                    event.target.value,
                                                )
                                            }
                                            className="min-h-24 w-full resize-y rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs focus-visible:outline-2 focus-visible:outline-ring md:text-sm"
                                            aria-invalid={Boolean(
                                                form.errors.description,
                                            )}
                                            aria-describedby="description-hint brief-description-error"
                                        />
                                        <InputError
                                            id="brief-description-error"
                                            message={form.errors.description}
                                        />
                                        <p
                                            id="description-hint"
                                            className="text-xs text-muted-foreground"
                                        >
                                            Keep the customer-facing description
                                            brief.
                                        </p>
                                    </div>
                                </section>
                            ) : (
                                <section
                                    aria-label="Published product, read only"
                                    className="space-y-5"
                                >
                                    {product.published ? (
                                        <>
                                            <div className="flex items-center gap-3">
                                                <ProductStatus status="Published" />
                                                <span className="text-xs text-muted-foreground">
                                                    Read only
                                                </span>
                                            </div>
                                            <div>
                                                <p className="text-xs text-muted-foreground">
                                                    {product.published.category}
                                                </p>
                                                <h2 className="mt-2 text-2xl leading-tight font-semibold tracking-tight break-words">
                                                    {product.published.name}
                                                </h2>
                                            </div>
                                            <p className="text-sm leading-7 break-words whitespace-pre-wrap">
                                                {product.published
                                                    .description ||
                                                    'No description'}
                                            </p>
                                            <p className="text-3xl font-medium tabular-nums">
                                                {currency?.code}{' '}
                                                {product.published.price}
                                            </p>
                                            <p>
                                                {product.published
                                                    .requires_preparation ===
                                                false
                                                    ? 'Direct handoff'
                                                    : 'Requires preparation'}
                                            </p>
                                            <p className="border-t pt-4 text-xs text-muted-foreground">
                                                Customers see the published menu
                                                details. Preparation settings
                                                only affect Service.
                                            </p>
                                        </>
                                    ) : (
                                        <>
                                            <ProductStatus status="Unpublished" />
                                            <h2 className="text-lg font-semibold">
                                                No published version yet
                                            </h2>
                                            <p className="text-sm text-muted-foreground">
                                                This product is saved in your
                                                catalog only. Publish when the
                                                category and price are ready.
                                            </p>
                                        </>
                                    )}
                                </section>
                            )}
                            <div className="mt-6 space-y-2 border-t pt-4">
                                <p
                                    className="text-xs text-muted-foreground"
                                    role="status"
                                >
                                    {form.isDirty
                                        ? 'Unsaved edits · not visible to customers'
                                        : product.status === 'Published'
                                          ? 'Saved and published versions match'
                                          : product.published
                                            ? 'Saved changes · not yet published'
                                            : 'Saved in the catalog · not yet published'}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {view === 'published'
                                        ? form.isDirty
                                            ? 'Save your edits in Quick edit before publishing.'
                                            : 'Publish updates active branch menus immediately.'
                                        : saveAction === 'both'
                                          ? 'Saves this version and updates public menus immediately.'
                                          : 'Saving won’t change the public menu.'}
                                </p>
                            </div>
                        </div>
                    </div>
                    <footer className="shrink-0 border-t bg-background px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-7">
                        <div className="flex items-center justify-end gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                disabled={busy}
                                className="min-h-11"
                                onClick={onClose}
                            >
                                Cancel
                            </Button>
                            {view === 'edit' ? (
                                <div className="flex items-center">
                                    <PendingActionButton
                                        type="submit"
                                        processing={
                                            action === 'save' ||
                                            action === 'both'
                                        }
                                        pendingLabel={
                                            action === 'both'
                                                ? 'Publishing'
                                                : 'Saving'
                                        }
                                        status={
                                            action === 'both'
                                                ? 'Saving and publishing product'
                                                : 'Saving product'
                                        }
                                        disabled={
                                            busy ||
                                            Boolean(publicationError) ||
                                            (saveAction === 'save'
                                                ? !form.isDirty
                                                : !form.isDirty &&
                                                  !needsPublication)
                                        }
                                        className="h-11 min-w-36 rounded-r-none"
                                    >
                                        {saveAction === 'both'
                                            ? 'Save & publish'
                                            : 'Save'}
                                    </PendingActionButton>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button
                                                type="button"
                                                disabled={busy}
                                                aria-label="Choose save action"
                                                className="h-11 w-11 rounded-l-none border-l border-primary-foreground/30 px-0"
                                            >
                                                <ChevronDown aria-hidden="true" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            side="top"
                                            align="end"
                                            className="w-72 max-w-[calc(100vw-2.5rem)] p-1.5"
                                        >
                                            <DropdownMenuLabel className="text-xs font-normal text-muted-foreground">
                                                Choose the main button’s action
                                            </DropdownMenuLabel>
                                            <DropdownMenuRadioGroup
                                                value={saveAction}
                                                onValueChange={setSaveAction}
                                            >
                                                {[
                                                    {
                                                        value: 'save',
                                                        label: 'Save',
                                                        description:
                                                            'Keep changes in the catalog only',
                                                    },
                                                    {
                                                        value: 'both',
                                                        label: 'Save & publish',
                                                        description:
                                                            'Save changes and update public menus',
                                                    },
                                                ].map((option) => (
                                                    <DropdownMenuRadioItem
                                                        key={option.value}
                                                        value={option.value}
                                                        className="min-h-16 items-start gap-2 py-3 pl-3 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset data-[state=checked]:bg-secondary/50 [&>span:first-child]:hidden"
                                                    >
                                                        <Check
                                                            aria-hidden="true"
                                                            className={
                                                                saveAction ===
                                                                option.value
                                                                    ? 'mt-0.5 size-4 shrink-0 text-primary'
                                                                    : 'invisible mt-0.5 size-4 shrink-0'
                                                            }
                                                        />
                                                        <span className="grid gap-1">
                                                            <span className="font-medium">
                                                                {option.label}
                                                            </span>
                                                            <span className="text-xs text-muted-foreground">
                                                                {
                                                                    option.description
                                                                }
                                                            </span>
                                                        </span>
                                                    </DropdownMenuRadioItem>
                                                ))}
                                            </DropdownMenuRadioGroup>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>
                            ) : (
                                <PendingActionButton
                                    type="button"
                                    processing={action === 'publish'}
                                    pendingLabel="Publishing"
                                    status="Publishing saved product"
                                    disabled={
                                        busy ||
                                        form.isDirty ||
                                        !needsPublication ||
                                        Boolean(publicationError)
                                    }
                                    className="min-h-11"
                                    onClick={() => submit('publish')}
                                >
                                    Publish
                                </PendingActionButton>
                            )}
                        </div>
                    </footer>
                </form>
            </SheetContent>
            <Dialog
                open={Boolean(leave)}
                onOpenChange={(open) => {
                    if (!open && !busy) setLeave(null);
                }}
            >
                <DialogContent
                    overlayClassName="bg-black/30"
                    onOpenAutoFocus={rememberDialogFocus}
                    onCloseAutoFocus={restoreDialogFocus}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {leave === 'close'
                                ? 'Discard unsaved edits?'
                                : 'Open the dedicated page?'}
                        </DialogTitle>
                        <DialogDescription>
                            {leave === 'close'
                                ? 'Your saved catalog and published menu will stay unchanged.'
                                : 'Choose what happens to your unsaved brief before leaving.'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="flex-wrap">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => setLeave(null)}
                        >
                            Keep editing
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => {
                                if (leave) navigate(leave);
                            }}
                        >
                            {leave === 'close'
                                ? 'Discard & close'
                                : 'Discard & open'}
                        </Button>
                        {leave !== 'close' && (
                            <PendingActionButton
                                type="button"
                                processing={action === 'save'}
                                pendingLabel="Saving"
                                status="Saving before opening the product editor"
                                disabled={busy}
                                onClick={() => {
                                    if (leave) submit('save', leave);
                                }}
                            >
                                Save & open
                            </PendingActionButton>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Sheet>
    );
}
