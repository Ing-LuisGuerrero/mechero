import { Form, Head, Link } from '@inertiajs/react';
import {
    PermissionList,
    templateNames,
    type Role,
} from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { respond } from '@/routes/offers';
import { index } from '@/routes/teams';

type Offer =
    | { status: 'accepted' | 'declined' | 'expired' | 'cancelled' }
    | {
          status: 'pending';
          restaurant: { name: string };
          inviter: string;
          authorizer: string | null;
          role: Role;
          expires_at: string;
          dashboard: boolean;
          service: boolean;
          selectable: boolean;
          revision: string;
      };

export default function EmploymentOffer({
    id,
    offer,
}: {
    id: number;
    offer: Offer;
}) {
    return (
        <section className="space-y-5 rounded-xl border bg-card p-5 wrap-anywhere sm:p-6">
            <Head title="Employee invitation" />
            <Link
                href={index()}
                className="text-sm underline underline-offset-4"
            >
                Back to teams
            </Link>
            {offer.status !== 'pending' ? (
                <h1 role="status" className="text-2xl font-semibold">
                    Invitation {offer.status}
                </h1>
            ) : (
                <>
                    <header className="space-y-1">
                        <h1 className="text-2xl font-semibold">
                            Join {offer.restaurant.name}
                        </h1>
                        <p className="text-sm">Invited by {offer.inviter}</p>
                        {offer.authorizer && (
                            <p className="text-sm">
                                Current authorizer: {offer.authorizer}
                            </p>
                        )}
                        <p className="text-sm text-muted-foreground">
                            Expires{' '}
                            <time dateTime={offer.expires_at}>
                                {new Date(offer.expires_at).toLocaleString(
                                    undefined,
                                    { dateStyle: 'medium', timeStyle: 'long' },
                                )}
                            </time>
                        </p>
                    </header>
                    <div className="space-y-3">
                        <h2 className="font-semibold">
                            {offer.role.name}{' '}
                            <span className="text-sm font-normal text-muted-foreground">
                                #{offer.role.id} ·{' '}
                                {templateNames[offer.role.template]}
                            </span>
                        </h2>
                        <PermissionList role={offer.role} />
                        <p className="text-sm">
                            Dashboard:{' '}
                            {offer.dashboard ? 'Included' : 'No access'} ·
                            Service: {offer.service ? 'Included' : 'No access'}
                        </p>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {offer.selectable
                            ? 'Accepting adds you as an employee with this role. You’ll sign in to each area separately.'
                            : 'A branch is unavailable. Ask the restaurant to change the role before you accept.'}
                    </p>
                    <Form {...respond.form(id)}>
                        {({ processing, errors }) => (
                            <div className="flex flex-wrap gap-3">
                                <input
                                    type="hidden"
                                    name="revision"
                                    value={offer.revision}
                                />
                                {(errors.decision || errors.revision) && (
                                    <p
                                        role="alert"
                                        className="w-full text-sm text-destructive"
                                    >
                                        {errors.decision ?? errors.revision}
                                    </p>
                                )}
                                <Button
                                    disabled={processing || !offer.selectable}
                                    type="submit"
                                    name="decision"
                                    value="accept"
                                >
                                    Accept invitation
                                </Button>
                                <Button
                                    variant="outline"
                                    disabled={processing}
                                    type="submit"
                                    name="decision"
                                    value="decline"
                                >
                                    Decline invitation
                                </Button>
                            </div>
                        )}
                    </Form>
                </>
            )}
        </section>
    );
}
