import { Head, Link, usePage, useRemember } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpRight,
    ChevronDown,
    ChevronRight,
    Folder,
    Plus,
    Search,
    X,
} from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { randomUuid } from '@/lib/uuid';
import { show } from '@/routes/menu';
import { create } from '@/routes/products';
import type { Currency } from './price-field';
import ProductFlyout from './product-flyout';
import ProductStatus from './product-status';
import type { CatalogProduct, Category } from './types';

type Props = {
    currency: Currency;
    products: CatalogProduct[];
    categories: Category[];
    branches: { name: string; slug: string }[];
};

const statuses: CatalogProduct['status'][] = [
    'Unpublished',
    'Unpublished changes',
    'Published',
];

export default function Products({
    products,
    categories,
    branches,
    currency,
}: Props) {
    const restaurant = usePage().props.currentTeam!.slug;
    const readOnly = usePage().props.dashboard!.readOnly;
    const [query, setQuery] = useState('');
    const [categoryFilters, setCategoryFilters] = useState<string[]>([]);
    const [statusFilters, setStatusFilters] = useState<string[]>([]);
    const [sort, setSort] = useState<'name' | 'price'>('name');
    const [descending, setDescending] = useState(false);
    const [selected, setSelected] = useRemember<{
        id: number;
        key: string;
    } | null>(null, `catalog:${restaurant}:selected`);
    const trigger = useRef<HTMLButtonElement | null>(null);
    const search = useRef<HTMLInputElement | null>(null);
    const filterGroups = [
        {
            label: 'Category',
            selected: categoryFilters,
            set: setCategoryFilters,
            options: [
                ...categories.map((category) => ({
                    value: String(category.id),
                    label: category.name,
                })),
                { value: '', label: 'No category' },
            ],
        },
        {
            label: 'Publication status',
            selected: statusFilters,
            set: setStatusFilters,
            options: statuses.map((status) => ({
                value: status,
                label: status,
            })),
        },
    ];
    const filtered = products.filter(
        (product) =>
            `${product.name} ${product.description ?? ''}`
                .toLocaleLowerCase()
                .includes(query.trim().toLocaleLowerCase()) &&
            (!categoryFilters.length ||
                categoryFilters.includes(String(product.category_id ?? ''))) &&
            (!statusFilters.length || statusFilters.includes(product.status)),
    );
    const groups = [
        ...categories.map((category) => ({
            id: category.id,
            name: category.name,
        })),
        { id: null, name: 'No category' },
    ]
        .map((category) => ({
            ...category,
            products: filtered
                .filter((product) => product.category_id === category.id)
                .sort((a, b) => {
                    const result =
                        sort === 'name'
                            ? a.name.localeCompare(b.name)
                            : a.price === null
                              ? b.price === null
                                  ? 0
                                  : -1
                              : b.price === null
                                ? 1
                                : Number(a.price) - Number(b.price);
                    return (
                        (result || a.name.localeCompare(b.name)) *
                        (descending ? -1 : 1)
                    );
                }),
        }))
        .filter((group) => group.products.length);
    const product = products.find((item) => item.id === selected?.id);
    const hasFilters = Boolean(
        query || categoryFilters.length || statusFilters.length,
    );

    function clearFilters() {
        setQuery('');
        setCategoryFilters([]);
        setStatusFilters([]);
    }

    return (
        <main className="w-full max-w-7xl space-y-7 p-4 md:p-10">
            <Head title="Products" />
            <header className="flex items-start justify-between gap-4">
                <div>
                    <p className="text-xs font-semibold tracking-widest text-muted-foreground uppercase">
                        Restaurant catalog
                    </p>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight">
                        Products
                    </h1>
                    <p className="mt-2 max-w-md text-sm text-muted-foreground">
                        {readOnly
                            ? 'This restaurant is read-only.'
                            : 'Find a product, edit the essentials, publish when ready.'}
                    </p>
                </div>
                {!readOnly && (
                    <Button asChild className="mt-1 min-h-11 shrink-0">
                        <Link href={create(restaurant)}>
                            <Plus aria-hidden="true" /> New product
                        </Link>
                    </Button>
                )}
            </header>
            <section aria-label="Product catalog" className="space-y-4">
                <div className="flex flex-wrap gap-2">
                    <div className="relative w-full sm:max-w-sm sm:flex-1">
                        <Search
                            aria-hidden="true"
                            className="pointer-events-none absolute top-3.5 left-3 size-4 text-muted-foreground"
                        />
                        <Input
                            ref={search}
                            aria-label="Search products"
                            placeholder="Search products…"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            className="h-11 bg-card pl-9"
                            type="search"
                        />
                    </div>
                    {filterGroups.map((group) => (
                        <DropdownMenu key={group.label}>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="outline"
                                    className="min-h-11 flex-1 sm:flex-none"
                                >
                                    {group.label}
                                    {group.selected.length > 0 && (
                                        <span className="rounded bg-secondary px-1.5 text-xs">
                                            {group.selected.length}
                                        </span>
                                    )}
                                    <ChevronDown aria-hidden="true" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="start"
                                className="max-h-80 w-64 overflow-y-auto"
                            >
                                <DropdownMenuLabel>
                                    {group.label} · choose several
                                </DropdownMenuLabel>
                                <DropdownMenuSeparator />
                                {group.options.map((option) => (
                                    <DropdownMenuCheckboxItem
                                        key={option.value}
                                        className="min-h-11"
                                        checked={group.selected.includes(
                                            option.value,
                                        )}
                                        onSelect={(event) =>
                                            event.preventDefault()
                                        }
                                        onCheckedChange={(checked) =>
                                            group.set(
                                                checked
                                                    ? [
                                                          ...group.selected,
                                                          option.value,
                                                      ]
                                                    : group.selected.filter(
                                                          (value) =>
                                                              value !==
                                                              option.value,
                                                      ),
                                            )
                                        }
                                    >
                                        <span className="min-w-0 break-words">
                                            {option.label}
                                        </span>
                                    </DropdownMenuCheckboxItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    ))}
                </div>
                {hasFilters && (
                    <div
                        className="flex flex-wrap items-center gap-2"
                        aria-label="Active filters"
                    >
                        {query && (
                            <Button
                                size="sm"
                                variant="secondary"
                                className="h-auto min-h-9 max-w-full text-left whitespace-normal"
                                aria-label={`Remove search: ${query}`}
                                onClick={() => setQuery('')}
                            >
                                <span className="min-w-0 break-words">
                                    Search: {query}
                                </span>
                                <X aria-hidden="true" />
                            </Button>
                        )}
                        {filterGroups.flatMap((group) =>
                            group.options
                                .filter((option) =>
                                    group.selected.includes(option.value),
                                )
                                .map((option) => (
                                    <Button
                                        key={`${group.label}-${option.value}`}
                                        size="sm"
                                        variant="secondary"
                                        className="h-auto min-h-9 max-w-full text-left whitespace-normal"
                                        aria-label={`Remove ${group.label.toLowerCase()}: ${option.label}`}
                                        onClick={() =>
                                            group.set(
                                                group.selected.filter(
                                                    (value) =>
                                                        value !== option.value,
                                                ),
                                            )
                                        }
                                    >
                                        <span className="min-w-0 break-words">
                                            {option.label}
                                        </span>
                                        <X aria-hidden="true" />
                                    </Button>
                                )),
                        )}
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={clearFilters}
                        >
                            Clear filters
                        </Button>
                    </div>
                )}
                <div className="flex flex-wrap justify-between gap-2 text-xs text-muted-foreground">
                    <p role="status">
                        {filtered.length} of {products.length} products
                    </p>
                    <p>Prices shown are saved catalog prices</p>
                </div>
                <div className="overflow-hidden rounded-lg border bg-card">
                    <table className="w-full table-fixed text-left text-sm">
                        <caption className="sr-only">
                            Products grouped by category. Open a product for
                            quick editing.
                        </caption>
                        <thead className="border-b bg-secondary/40 text-xs text-muted-foreground">
                            <tr>
                                {(['name', 'price'] as const).map((field) => (
                                    <th
                                        key={field}
                                        scope="col"
                                        className={
                                            field === 'price'
                                                ? 'w-32 px-3 py-2 text-right sm:px-5 md:w-[20%]'
                                                : 'px-3 py-2 sm:px-5 md:w-[55%]'
                                        }
                                        aria-sort={
                                            sort === field
                                                ? descending
                                                    ? 'descending'
                                                    : 'ascending'
                                                : 'none'
                                        }
                                    >
                                        <button
                                            className="inline-flex min-h-9 items-center gap-1 rounded font-medium focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring"
                                            onClick={() => {
                                                setSort(field);
                                                setDescending(
                                                    sort === field
                                                        ? !descending
                                                        : false,
                                                );
                                            }}
                                        >
                                            {field === 'name'
                                                ? 'Product'
                                                : 'Saved price'}
                                            {sort === field &&
                                                (descending ? (
                                                    <ArrowDown
                                                        aria-hidden="true"
                                                        size={13}
                                                    />
                                                ) : (
                                                    <ArrowUp
                                                        aria-hidden="true"
                                                        size={13}
                                                    />
                                                ))}
                                        </button>
                                    </th>
                                ))}
                                <th
                                    scope="col"
                                    className="hidden px-5 py-3 font-medium md:table-cell md:w-[25%]"
                                >
                                    Publication status
                                </th>
                            </tr>
                        </thead>
                        {groups.map((group) => (
                            <tbody key={group.id ?? 'uncategorized'}>
                                <tr className="border-b bg-background">
                                    <th
                                        scope="rowgroup"
                                        colSpan={2}
                                        className="px-3 py-2 font-medium text-muted-foreground sm:px-5"
                                    >
                                        <span className="flex items-center gap-2 text-xs">
                                            <Folder
                                                aria-hidden="true"
                                                className="size-3.5 text-primary"
                                            />
                                            <span className="min-w-0 break-words">
                                                {group.name}
                                            </span>
                                            <span className="shrink-0 font-normal">
                                                {group.products.length}
                                            </span>
                                        </span>
                                    </th>
                                    <td
                                        aria-hidden="true"
                                        className="hidden md:table-cell"
                                    />
                                </tr>
                                {group.products.map((item) => (
                                    <tr
                                        key={item.id}
                                        className="border-b last:border-b-0 focus-within:bg-secondary/20 hover:bg-secondary/20"
                                    >
                                        <td className="px-3 py-3 sm:px-5">
                                            {readOnly ? (
                                                item.name
                                            ) : (
                                                <button
                                                    className="flex min-h-11 w-full items-center justify-between gap-3 rounded text-left font-medium break-words focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring"
                                                    onClick={(event) => {
                                                        trigger.current =
                                                            event.currentTarget;
                                                        setSelected({
                                                            id: item.id,
                                                            key: `catalog:${restaurant}:${item.id}:${randomUuid()}`,
                                                        });
                                                    }}
                                                    aria-haspopup="dialog"
                                                >
                                                    <span className="min-w-0 break-words">
                                                        {item.name}
                                                    </span>
                                                    <ChevronRight
                                                        aria-hidden="true"
                                                        className="hidden size-4 shrink-0 text-muted-foreground sm:block"
                                                    />
                                                </button>
                                            )}
                                            <span className="mt-1 block md:hidden">
                                                <ProductStatus
                                                    status={item.status}
                                                />
                                            </span>
                                        </td>
                                        <td className="px-3 py-3 text-right wrap-anywhere tabular-nums sm:px-5">
                                            {item.price === null ? (
                                                <span className="text-muted-foreground">
                                                    Not set
                                                </span>
                                            ) : (
                                                `${currency?.code} ${item.price}`
                                            )}
                                        </td>
                                        <td className="hidden px-5 py-3 md:table-cell">
                                            <ProductStatus
                                                status={item.status}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        ))}
                    </table>
                    {!filtered.length && (
                        <div className="space-y-2 px-5 py-12 text-center">
                            <h2 className="text-lg font-semibold">
                                {products.length
                                    ? 'No matching products'
                                    : 'Your catalog is empty'}
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                {products.length
                                    ? 'Try another search or remove a filter.'
                                    : 'Add your first product to get started.'}
                            </p>
                            {hasFilters && (
                                <Button
                                    variant="outline"
                                    onClick={clearFilters}
                                >
                                    Clear filters
                                </Button>
                            )}
                        </div>
                    )}
                    <p className="border-t px-3 py-3 text-xs text-muted-foreground sm:px-5">
                        Saving updates the catalog. Only publishing updates
                        public branch menus.
                    </p>
                </div>
            </section>
            <section className="border-t pt-5">
                <h2 className="text-sm font-semibold">Public branch menus</h2>
                {!branches.length && (
                    <p className="mt-2 text-sm text-muted-foreground">
                        Menu links appear here when a branch is active.
                    </p>
                )}
                <ul className="mt-2 flex flex-wrap gap-4">
                    {branches.map((branch) => (
                        <li key={branch.slug}>
                            <a
                                className="inline-flex min-h-9 items-center gap-1 text-sm underline underline-offset-4"
                                href={show.url([restaurant, branch.slug])}
                            >
                                {branch.name}
                                <ArrowUpRight aria-hidden="true" size={14} />
                            </a>
                        </li>
                    ))}
                </ul>
            </section>
            {!readOnly && product && selected && (
                <ProductFlyout
                    key={selected.key}
                    rememberKey={selected.key}
                    product={product}
                    currency={currency}
                    categories={categories}
                    restaurant={restaurant}
                    onClose={() => setSelected(null)}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        (trigger.current?.isConnected
                            ? trigger.current
                            : search.current
                        )?.focus();
                    }}
                />
            )}
        </main>
    );
}
