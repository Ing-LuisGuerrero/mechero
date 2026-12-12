import { Head } from '@inertiajs/react';
import { ChevronRight, MapPin } from 'lucide-react';
import AreaSignOut from '@/components/area-sign-out';
import { branch, index as allBranches } from '@/routes/service';
import { index } from '@/routes/teams';

export default function ServiceBranches({
    restaurants,
    canSwitch,
    unavailable,
    session,
    revision,
}: {
    restaurants: {
        name: string;
        slug: string;
        branches: { id: number; name: string }[];
    }[];
    canSwitch: boolean;
    unavailable: boolean;
    session: string;
    revision: string;
}) {
    return (
        <>
            <Head title="Choose a branch" />
            {unavailable && restaurants.length > 0 && (
                <p role="status" className="rounded-lg bg-muted p-4 text-sm">
                    Service is unavailable at that location. Choose another
                    branch below.
                </p>
            )}
            {restaurants.length ? (
                restaurants.map(({ name, slug, branches }) => (
                    <section key={slug} className="space-y-2">
                        <h2 className="font-medium wrap-anywhere">{name}</h2>
                        <ul className="divide-y rounded-lg border">
                            {branches.map((location) => (
                                <li key={location.id}>
                                    <a
                                        href={branch.url([slug, location.id])}
                                        className="flex items-center gap-3 rounded-lg p-4 hover:bg-accent focus-visible:outline-ring"
                                    >
                                        <MapPin className="size-5 shrink-0 text-muted-foreground" />
                                        <span className="flex-1 wrap-anywhere">
                                            {location.name}
                                            <span className="sr-only">
                                                {' '}
                                                at {name}
                                            </span>
                                        </span>
                                        <ChevronRight className="size-4 shrink-0" />
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))
            ) : (
                <p className="rounded-lg bg-muted p-4 text-sm">
                    No branches are available. Ask your restaurant owner for
                    Service access.
                </p>
            )}
            <div className="flex flex-wrap items-center gap-3">
                {canSwitch ? (
                    <a
                        href={allBranches.url()}
                        className="text-sm underline underline-offset-4"
                    >
                        All restaurants
                    </a>
                ) : (
                    <a
                        href={index.url()}
                        className="text-sm underline underline-offset-4"
                    >
                        Account and teams
                    </a>
                )}
                <AreaSignOut
                    area="service"
                    session={session}
                    revision={revision}
                />
            </div>
        </>
    );
}

ServiceBranches.layout = {
    title: 'Choose a branch',
    description: 'Select where you’ll use Service.',
};
