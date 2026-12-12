import { Form, Head, Link } from '@inertiajs/react';
import ReactivationRoles from '@/components/reactivation-roles';
import type { Role } from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { respond } from '@/routes/reactivation-response';
import { index } from '@/routes/teams';

type Props =
    | { status: 'expired' | 'declined' | 'accepted' | 'cancelled' }
    | {
          status: 'pending';
          id: number;
          restaurant: string;
          owner: string;
          roles: Role[];
          expires: string;
          revision: string;
      };

export default function ReactivationResponse(props: Props) {
    return (
        <section className="space-y-5 rounded-xl border bg-card p-5 wrap-anywhere sm:p-6">
            <Head title="Reactivation request" />
            <Link
                className="text-sm underline underline-offset-4"
                href={index()}
            >
                Back to teams
            </Link>
            {props.status !== 'pending' ? (
                <h1 className="text-2xl font-semibold" role="status">
                    Reactivation {props.status}
                </h1>
            ) : (
                <>
                    <header className="space-y-1">
                        <h1 className="text-2xl font-semibold">
                            Return to {props.restaurant}
                        </h1>
                        <p className="text-sm">
                            Requested by {props.owner} · Expires{' '}
                            {new Date(props.expires).toLocaleString()}
                        </p>
                    </header>
                    {props.roles.length ? (
                        <>
                            <ReactivationRoles roles={props.roles} />
                            <p className="text-sm">
                                Only these roles will apply. No other previous
                                roles or delegation rights will return. Sign in
                                separately to access each area.
                            </p>
                        </>
                    ) : (
                        <p>
                            The owner must update the proposed roles before you
                            can accept.
                        </p>
                    )}
                    <Form {...respond.form(props.id)}>
                        {({ processing, errors }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="revision"
                                    value={props.revision}
                                />
                                {errors.decision && (
                                    <p
                                        role="alert"
                                        className="mb-3 text-destructive"
                                    >
                                        {errors.decision}
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-3">
                                    <Button
                                        name="decision"
                                        value="accept"
                                        disabled={
                                            processing || !props.roles.length
                                        }
                                    >
                                        Accept reactivation
                                    </Button>
                                    <Button
                                        name="decision"
                                        value="decline"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        Decline
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </>
            )}
        </section>
    );
}
