import { Head } from '@inertiajs/react';
import { ChevronRight, Store } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { dashboard, dashboardSignIn } from '@/routes';

export default function Restaurants({
    restaurants,
}: {
    restaurants: { name: string; slug: string }[];
}) {
    return (
        <>
            <Head title="Choose a restaurant" />
            {restaurants.length ? (
                <ul className="divide-y rounded-lg border">
                    {restaurants.map(({ name, slug }) => (
                        <li key={slug}>
                            <a
                                href={dashboard.url(slug)}
                                className="flex items-center gap-3 rounded-lg p-4 hover:bg-accent focus-visible:outline-ring"
                            >
                                <Store className="size-5 shrink-0 text-muted-foreground" />
                                <span className="flex-1 font-medium wrap-anywhere">
                                    {name}
                                </span>
                                <ChevronRight className="size-4 shrink-0" />
                            </a>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm">
                    No restaurants are available. Ask your restaurant owner for
                    Dashboard access.
                </p>
            )}
            <Button variant="outline" asChild className="w-full">
                <a href={dashboardSignIn.url()}>Sign in as someone else</a>
            </Button>
        </>
    );
}

Restaurants.layout = {
    title: 'Choose a restaurant',
    description: 'Open a restaurant’s Dashboard.',
};
