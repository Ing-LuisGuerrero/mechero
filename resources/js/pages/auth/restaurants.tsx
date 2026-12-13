import { Head } from '@inertiajs/react';
import { ChevronRight, Store } from 'lucide-react';
import { useEffect, useState } from 'react';
import AreaSignOut from '@/components/area-sign-out';
import DashboardReentry from '@/components/dashboard-reentry';
import { readLoginPairing, storeLoginPairing } from '@/lib/login-pairing';
import { dashboard, terminalManagement } from '@/routes';
import { index } from '@/routes/teams';

export default function Restaurants({
    restaurants,
}: {
    restaurants: { name: string; slug: string; requiresLogin: boolean }[];
}) {
    const [pairing] = useState(readLoginPairing);
    useEffect(() => {
        storeLoginPairing('');
    }, []);
    return (
        <>
            <Head title="Choose a restaurant" />
            {pairing && (
                <p className="text-sm">
                    Select the restaurant for this shared terminal.
                </p>
            )}
            {restaurants.length ? (
                <ul className="divide-y rounded-lg border">
                    {restaurants.map(({ name, slug, requiresLogin }) =>
                        requiresLogin ? (
                            <li key={slug} className="space-y-2 p-4">
                                <p className="font-medium wrap-anywhere">
                                    {name}
                                </p>
                                <DashboardReentry
                                    slug={slug}
                                    pairing={pairing}
                                />
                            </li>
                        ) : (
                            <li key={slug}>
                                <a
                                    href={
                                        pairing
                                            ? terminalManagement.url(slug) +
                                              pairing
                                            : dashboard.url(slug)
                                    }
                                    className="flex items-center gap-3 rounded-lg p-4 hover:bg-accent focus-visible:outline-ring"
                                >
                                    <Store className="size-5 shrink-0 text-muted-foreground" />
                                    <span className="flex-1 font-medium wrap-anywhere">
                                        {name}
                                    </span>
                                    <ChevronRight className="size-4 shrink-0" />
                                </a>
                            </li>
                        ),
                    )}
                </ul>
            ) : (
                <p className="text-sm">
                    No restaurants are available. Ask your restaurant owner for
                    Dashboard access.
                </p>
            )}
            <div className="flex flex-wrap items-center gap-3">
                <a
                    href={index.url()}
                    className="text-sm underline underline-offset-4"
                >
                    Account and teams
                </a>
                <AreaSignOut area="dashboard" />
            </div>
        </>
    );
}

Restaurants.layout = {
    title: 'Choose a restaurant',
    description: 'Open a restaurant’s Dashboard.',
};
