import { Head, Link, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import CreateTeamModal from '@/components/create-team-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';
import { show } from '@/routes/offers';
import { show as review } from '@/routes/reactivation-response';
import { branches } from '@/routes/service';
import { edit as managePin } from '@/routes/service-pin';
import { departure, edit, index } from '@/routes/teams';
import type { Team } from '@/types';

export default function TeamsIndex({
    teams,
    employmentOffers,
    reactivations,
    departures,
}: {
    departures: { name: string; slug: string; status: 'active' | 'inactive' }[];
    reactivations: { id: number; name: string }[];
    employmentOffers: { id: number; name: string }[];
    teams: (Team & {
        canRename: boolean;
        canManagePin: boolean;
        dashboard: boolean;
        serviceBranches: string[];
    })[];
}) {
    const { errors } = usePage().props;
    const inactive = departures.filter((team) => team.status === 'inactive');

    return (
        <>
            <Head title="Teams" />
            {errors.employment && (
                <p role="alert" className="text-destructive">
                    {errors.employment}
                </p>
            )}
            {reactivations.length > 0 && (
                <section className="space-y-3 rounded-xl border bg-card p-5 sm:p-6">
                    <h2 className="text-lg font-semibold">
                        Reactivation requests
                    </h2>
                    {reactivations.map(({ id, name }) => (
                        <div
                            key={id}
                            className="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
                        >
                            <span className="wrap-anywhere">{name}</span>
                            <Button asChild size="sm">
                                <Link href={review(id)}>
                                    Review reactivation
                                    <span className="sr-only"> at {name}</span>
                                </Link>
                            </Button>
                        </div>
                    ))}
                </section>
            )}
            {employmentOffers.length > 0 && (
                <section className="space-y-3 rounded-xl border bg-card p-5 sm:p-6">
                    <h2 className="text-lg font-semibold">
                        Employee invitations
                    </h2>
                    {employmentOffers.map(({ id, name }) => (
                        <div
                            key={id}
                            className="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
                        >
                            <span className="wrap-anywhere">{name}</span>
                            <Button asChild size="sm">
                                <Link href={show(id)}>
                                    Review invitation
                                    <span className="sr-only">
                                        {' '}
                                        from {name}
                                    </span>
                                </Link>
                            </Button>
                        </div>
                    ))}
                </section>
            )}
            <section
                aria-labelledby="teams-heading"
                className="space-y-5 rounded-xl border bg-card p-5 sm:p-6"
            >
                <header className="flex flex-wrap items-center justify-between gap-3">
                    <div className="space-y-1">
                        <h1
                            id="teams-heading"
                            className="text-2xl font-semibold tracking-tight"
                        >
                            Teams
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Dashboard and Service require separate sign-ins.
                        </p>
                    </div>
                    <CreateTeamModal>
                        <Button data-test="teams-new-team-button">
                            <Plus /> New restaurant
                        </Button>
                    </CreateTeamModal>
                </header>
                {!teams.some(
                    (team) => team.dashboard || team.serviceBranches.length > 0,
                ) && (
                    <p className="rounded-md bg-muted p-4 text-sm">
                        No restaurant areas are available. Ask your restaurant
                        owner for access.
                    </p>
                )}
                {teams.length ? (
                    <ul className="divide-y border-t">
                        {teams.map((team) => (
                            <li
                                key={team.id}
                                data-test="team-row"
                                className="space-y-3 py-4 last:pb-0"
                            >
                                <div className="min-w-0 space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium wrap-anywhere">
                                            {team.name}
                                        </span>
                                        {team.isPersonal && (
                                            <Badge variant="secondary">
                                                Personal
                                            </Badge>
                                        )}
                                    </div>
                                    {team.serviceBranches.length > 0 && (
                                        <p className="text-sm wrap-anywhere text-muted-foreground">
                                            Service:{' '}
                                            {team.serviceBranches.join(', ')}
                                        </p>
                                    )}
                                    {!team.isPersonal &&
                                        !team.dashboard &&
                                        !team.serviceBranches.length && (
                                            <p className="text-sm text-muted-foreground">
                                                No areas available
                                            </p>
                                        )}
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {team.serviceBranches.length > 0 && (
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                        >
                                            <a href={branches.url(team.slug)}>
                                                Service
                                                <span className="sr-only">
                                                    : {team.name}
                                                </span>
                                            </a>
                                        </Button>
                                    )}
                                    {team.dashboard && (
                                        <Button asChild size="sm">
                                            <a href={dashboard.url(team.slug)}>
                                                Dashboard
                                                <span className="sr-only">
                                                    : {team.name}
                                                </span>
                                            </a>
                                        </Button>
                                    )}
                                    {team.canManagePin && (
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                        >
                                            <Link href={managePin(team.slug)}>
                                                Manage PIN
                                                <span className="sr-only">
                                                    {' '}
                                                    at {team.name}
                                                </span>
                                            </Link>
                                        </Button>
                                    )}
                                    {team.canRename && (
                                        <Button
                                            asChild
                                            variant="outline"
                                            size="sm"
                                        >
                                            <Link
                                                href={edit(team.slug)}
                                                data-test="team-edit-button"
                                            >
                                                Edit team
                                                <span className="sr-only">
                                                    : {team.name}
                                                </span>
                                            </Link>
                                        </Button>
                                    )}
                                    {departures.some(
                                        (item) => item.slug === team.slug,
                                    ) && <LeaveRestaurant {...team} />}
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="rounded-md bg-muted p-4 text-sm text-muted-foreground">
                        You don't belong to any teams yet.
                    </p>
                )}
            </section>
            {inactive.length > 0 && (
                <section className="space-y-3 rounded-xl border bg-card p-5 sm:p-6">
                    <h2 className="text-lg font-semibold">
                        Inactive employment
                    </h2>
                    {inactive.map((team) => (
                        <div
                            key={team.slug}
                            className="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
                        >
                            <span className="wrap-anywhere">{team.name}</span>
                            <LeaveRestaurant {...team} />
                        </div>
                    ))}
                </section>
            )}
        </>
    );
}

TeamsIndex.layout = { breadcrumbs: [{ title: 'Teams', href: index() }] };

function LeaveRestaurant({ slug, name }: { slug: string; name: string }) {
    return (
        <Button asChild variant="ghost" size="sm" className="text-destructive">
            <Link
                href={departure(slug)}
                aria-label={`Leave restaurant: ${name}`}
            >
                Leave restaurant
            </Link>
        </Button>
    );
}
