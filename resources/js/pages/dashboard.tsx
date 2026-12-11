import { Head, usePage } from '@inertiajs/react';
import { ArrowRight, Utensils } from 'lucide-react';
import { restaurants } from '@/routes';
import { index } from '@/routes/products';

export default function Dashboard() {
    const { currentTeam, dashboard } = usePage().props;
    return (
        <main className="w-full max-w-2xl space-y-6 p-6 md:p-10">
            <Head title="Dashboard" />
            <header className="space-y-2">
                <p className="text-sm font-medium text-muted-foreground">
                    Dashboard
                </p>
                <h1 className="text-3xl font-semibold tracking-tight wrap-anywhere">
                    {currentTeam!.name}
                </h1>
            </header>
            {dashboard?.catalog ? (
                <a
                    href={index.url(currentTeam!.slug)}
                    className="flex items-center gap-4 rounded-xl border bg-card p-5 hover:bg-accent"
                >
                    <Utensils className="size-5" />
                    <span className="flex-1">
                        <span className="font-medium">Product catalog</span>
                        <span className="block text-sm text-muted-foreground">
                            {dashboard.readOnly
                                ? 'View saved products. This restaurant is read-only.'
                                : 'Manage drafts and publish menu updates.'}
                        </span>
                    </span>
                    <ArrowRight className="size-4" />
                </a>
            ) : (
                <p className="text-muted-foreground">
                    No management tools are available for your role yet.
                </p>
            )}
            <a
                className="text-sm underline underline-offset-4"
                href={restaurants.url()}
            >
                Choose another restaurant
            </a>
        </main>
    );
}
