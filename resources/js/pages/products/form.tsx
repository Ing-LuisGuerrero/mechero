import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, publish, store, unpublish, update } from '@/routes/products';
import { store as storeCategory } from '@/routes/products/categories';
import PriceField, { type Currency } from './price-field';
import PreparationField from './preparation-field';

type Props = {
    currency: Currency;
    status: 'Unpublished' | 'Published' | 'Unpublished changes' | null;
    draftRevision: string | null;
    product: {
        id: number;
        name: string;
        description: string | null;
        category_id: number | null;
        price: string | null;
        requires_preparation: boolean;
    } | null;
    categories: { id: number; name: string }[];
};

export default function ProductForm({
    currency,
    product,
    status,
    categories,
    draftRevision,
}: Props) {
    const { currentTeam, errors, dashboard } = usePage().props;
    const headers = { 'X-Dashboard-Context': dashboard!.binding };
    const restaurant = currentTeam!.slug;
    const form = useForm({
        reviewed_draft: draftRevision,
        name: product?.name ?? '',
        description: product?.description ?? '',
        category_id: String(product?.category_id ?? ''),
        price: product?.price ?? '',
        requires_preparation: product?.requires_preparation ?? true,
        currency: currency?.code ?? null,
    });
    const category = useForm({ category: '' });
    const [adding, setAdding] = useState(false);
    const [action, setAction] = useState<
        'save' | 'publish' | 'unpublish' | null
    >(null);
    const publication =
        status === 'Published' || status === 'Unpublished changes';
    const title = product ? 'Edit product' : 'New product';
    const busy = form.processing || category.processing;

    function track(request: 'save' | 'publish' | 'unpublish') {
        return {
            headers,
            onStart: () => setAction(request),
            onFinish: () => setAction(null),
        };
    }

    function change(field: keyof typeof form.data, value: string) {
        form.setData(field, value);
        form.clearErrors(field);
    }

    if (dashboard!.readOnly) {
        return (
            <main className="max-w-2xl space-y-4 p-6 md:p-10">
                <Head title="Product catalog" />
                <Link className="underline" href={index(restaurant)}>
                    Products
                </Link>
                <h1 className="text-2xl font-semibold">
                    {product?.name ?? 'Product catalog'}
                </h1>
                <p>This restaurant is read-only.</p>
                {product && <p>{product.description}</p>}
                {product?.price && (
                    <p>
                        {currency?.code} {product.price}
                    </p>
                )}
            </main>
        );
    }

    return (
        <main className="w-full max-w-2xl space-y-6 p-6 md:p-10">
            <Head title={title} />
            <Link
                href={index(restaurant)}
                className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
            >
                <ChevronLeft size={16} /> Products
            </Link>
            <header>
                <h1 className="text-3xl font-semibold tracking-tight">
                    {title}
                </h1>
                <p className="mt-2 text-sm text-muted-foreground">
                    Save with just a name. Add a category and price when you’re
                    ready to publish.
                </p>
            </header>
            <form
                className="space-y-5 rounded-lg border bg-card p-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (busy || adding) return;
                    form.submit(
                        product
                            ? update([restaurant, product.id])
                            : store(restaurant),
                        {
                            preserveState: 'errors',
                            ...track('save'),
                        },
                    );
                }}
            >
                <div className="grid gap-2">
                    <Label htmlFor="product-name">Product name</Label>
                    <Input
                        id="product-name"
                        readOnly={form.processing}
                        required
                        maxLength={255}
                        value={form.data.name}
                        onChange={(e) => change('name', e.target.value)}
                    />
                    <InputError message={form.errors.name} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="description">Description (optional)</Label>
                    <textarea
                        id="description"
                        className="w-full resize-y rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs focus-visible:outline-ring md:text-sm"
                        rows={3}
                        readOnly={form.processing}
                        value={form.data.description}
                        onChange={(e) => change('description', e.target.value)}
                    />
                    <InputError message={form.errors.description} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="category">Category</Label>
                    <div className="flex flex-wrap gap-2">
                        <select
                            id="category"
                            disabled={form.processing}
                            className="min-w-32 flex-1 rounded-md border bg-background px-3 py-2 text-sm"
                            value={form.data.category_id}
                            onChange={(e) =>
                                change('category_id', e.target.value)
                            }
                        >
                            <option value="">No category</option>
                            {categories.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => setAdding(!adding)}
                        >
                            {adding ? 'Cancel' : 'New category'}
                        </Button>
                    </div>
                    <InputError message={form.errors.category_id} />
                </div>
                {adding && (
                    <div className="grid gap-2 rounded-md bg-muted p-3">
                        <Label htmlFor="new-category">New category name</Label>
                        <div className="flex flex-wrap gap-2">
                            <Input
                                autoFocus
                                id="new-category"
                                form="add-category"
                                className="min-w-32 flex-1"
                                readOnly={category.processing}
                                required
                                maxLength={255}
                                value={category.data.category}
                                onChange={(e) =>
                                    category.setData('category', e.target.value)
                                }
                            />
                            <PendingActionButton
                                form="add-category"
                                type="submit"
                                variant="secondary"
                                disabled={busy}
                                processing={category.processing}
                                pendingLabel="Adding"
                                status="Adding category"
                            >
                                Add category
                            </PendingActionButton>
                        </div>
                        <InputError message={category.errors.category} />
                    </div>
                )}
                <PreparationField
                    checked={form.data.requires_preparation}
                    disabled={busy}
                    onChange={(value) =>
                        form.setData('requires_preparation', value)
                    }
                />
                <PriceField
                    label="Restaurant price"
                    restaurant={restaurant}
                    currency={currency}
                    busy={form.processing}
                    price={form.data.price}
                    enteredCurrency={form.data.currency}
                    error={form.errors.price}
                    onChange={(price) => {
                        form.setData({
                            ...form.data,
                            price,
                            currency: currency?.code ?? null,
                        });
                        form.clearErrors('price');
                    }}
                />
                <SaveButton
                    data-test="product-save-button"
                    processing={action === 'save'}
                    disabled={busy || adding}
                />
            </form>
            <form
                id="add-category"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (busy) return;
                    category.submit(storeCategory(restaurant), {
                        headers,
                        preserveScroll: true,
                        onSuccess: (page) => {
                            change(
                                'category_id',
                                String(page.flash.selectedCategory),
                            );
                            category.reset();
                            setAdding(false);
                        },
                    });
                }}
            />
            {product && (
                <section className="space-y-3 border-t pt-5">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="font-semibold">Menu publication</h2>
                        <span className="rounded-full border px-2 py-1 text-xs">
                            {status}
                        </span>
                    </div>
                    <InputError
                        role="alert"
                        message={errors.publication ?? errors.reviewed_draft}
                    />
                    <p className="text-sm text-muted-foreground">
                        {form.isDirty
                            ? 'Save your edits before publishing.'
                            : publication
                              ? 'Customers see the last published version on every active branch menu.'
                              : 'This product is not on any branch menu.'}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <PendingActionButton
                            type="button"
                            variant="outline"
                            processing={action === 'publish'}
                            pendingLabel="Publishing"
                            status={
                                publication
                                    ? 'Publishing product changes'
                                    : 'Publishing product'
                            }
                            disabled={
                                busy ||
                                adding ||
                                form.isDirty ||
                                status === 'Published'
                            }
                            onClick={() =>
                                form.submit(publish([restaurant, product.id]), {
                                    ...track('publish'),
                                    preserveState: (page) =>
                                        !page.props.errors.publication,
                                })
                            }
                        >
                            {publication ? 'Publish changes' : 'Publish'}
                        </PendingActionButton>
                        {publication && (
                            <PendingActionButton
                                type="button"
                                variant="ghost"
                                processing={action === 'unpublish'}
                                pendingLabel="Unpublishing"
                                status="Unpublishing product"
                                disabled={busy || adding || form.isDirty}
                                onClick={() =>
                                    form.submit(
                                        unpublish([restaurant, product.id]),
                                        track('unpublish'),
                                    )
                                }
                            >
                                Unpublish
                            </PendingActionButton>
                        )}
                    </div>
                </section>
            )}
        </main>
    );
}
