import { Head } from '@inertiajs/react';
import { ChevronRight, Store } from 'lucide-react';
import AreaSignOut from '@/components/area-sign-out';
import { dashboard, terminalManagement } from '@/routes';
import { index } from '@/routes/teams';

export default function Restaurants({
    restaurants,
    dashboardSession,
    dashboardRevision,
}: {
    restaurants: { name: string; slug: string }[];
    dashboardSession: string;
    dashboardRevision: string;
}) {
    const pairing =
        typeof window !== 'undefined' &&
        /^#pair=[A-F0-9]{12}$/.test(location.hash);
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
                    {restaurants.map(({ name, slug }) => (
                        <li key={slug}>
                            <a
                                href={
                                    pairing
                                        ? terminalManagement.url(slug) +
                                          location.hash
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
                    ))}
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
                <AreaSignOut
                    area="dashboard"
                    session={dashboardSession}
                    revision={dashboardRevision}
                />
            </div>
        </>
    );
}

Restaurants.layout = {
    title: 'Choose a restaurant',
    description: 'Open a restaurant’s Dashboard.',
};
