import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowUpRight, Plus } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { show } from '@/routes/menu';
import { create, edit } from '@/routes/products';

type Props = {
    products: {
        id: number;
        name: string;
        price: string | null;
        published: object | null;
    }[];
    branches: { name: string; slug: string }[];
};

export default function Products({ products, branches }: Props) {
    const restaurant = usePage().props.currentTeam!.slug;
    return (
        <main className="w-full max-w-4xl space-y-8 p-6 md:p-10">
            <Head title="Products" />
            <header className="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p className="text-xs font-semibold tracking-widest text-muted-foreground uppercase">
                        Restaurant catalog
                    </p>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight">
                        Products
                    </h1>
                </div>
                <Button asChild>
                    <Link href={create(restaurant)}>
                        <Plus />
                        New product
                    </Link>
                </Button>
            </header>
            <div className="divide-y rounded-lg border bg-card">
                {products.length === 0 && (
                    <p className="p-6 text-muted-foreground">
                        Your catalog is empty. Add a product to get started.
                    </p>
                )}
                {products.map((product) => (
                    <Link
                        key={product.id}
                        href={edit([restaurant, product.id])}
                        className="flex items-center justify-between gap-4 px-5 py-4 hover:bg-muted"
                    >
                        <div className="min-w-0">
                            <p className="font-medium break-words">
                                {product.name}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {product.published
                                    ? 'Published'
                                    : 'Unpublished'}
                            </p>
                        </div>
                        <span className="shrink-0 text-sm tabular-nums">
                            {product.price === null
                                ? 'No price'
                                : `Saved price: $${product.price}`}
                        </span>
                    </Link>
                ))}
            </div>
            <section className="border-t pt-5">
                <h2 className="font-semibold">Public branch menus</h2>
                {branches.length === 0 && (
                    <p className="mt-2 text-sm text-muted-foreground">
                        Menu links appear here when a branch is active.
                    </p>
                )}
                <ul className="mt-2 flex flex-wrap gap-4">
                    {branches.map((branch) => (
                        <li key={branch.slug}>
                            <a
                                className="inline-flex items-center gap-1 text-sm underline underline-offset-4"
                                href={show.url([restaurant, branch.slug])}
                            >
                                {branch.name}
                                <ArrowUpRight size={14} />
                            </a>
                        </li>
                    ))}
                </ul>
            </section>
        </main>
    );
}
