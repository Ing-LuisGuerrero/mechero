import { usePage } from '@inertiajs/react';
import { CirclePause, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { type Role, RoleDetails } from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { AvailabilityDialog } from './availability-dialog';

export type RestaurantReview = {
    revision: string;
    invitations: number;
    reactivations: number;
    closedBranchIds: number[];
    employees: {
        id: number;
        name: string;
        owner: boolean;
        roles: Role[];
        delegated: Role[];
    }[];
};

export default function RestaurantAvailability({
    review,
    branches,
    requiresMfa,
}: {
    review: RestaurantReview;
    branches: { name: string; slug: string; status: string }[];
    requiresMfa: boolean;
}) {
    const { currentTeam, dashboard } = usePage().props;
    const withdrawn = dashboard!.readOnly;
    const [open, setOpen] = useState(false);

    return (
        <section aria-label="Restaurant availability">
            {withdrawn ? (
                <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-950 sm:p-5 dark:border-amber-900 dark:bg-amber-950/50 dark:text-amber-100">
                    <div className="flex flex-1 basis-72 items-start gap-3">
                        <CirclePause className="mt-0.5 size-5 shrink-0" />
                        <div className="space-y-1">
                            <h2 className="font-semibold">
                                Restaurant withdrawn
                            </h2>
                            <p className="text-sm">
                                Service and public menus are off at every
                                branch. You can review records and remove
                                access. Reactivate to edit settings again.
                            </p>
                        </div>
                    </div>
                    <Button onClick={() => setOpen(true)}>
                        <RotateCcw /> Reactivate restaurant
                    </Button>
                </div>
            ) : (
                <div className="flex flex-wrap items-center justify-between gap-4 border-t pt-6">
                    <div className="flex-1 basis-72 space-y-1">
                        <h2 className="font-semibold">
                            Restaurant availability
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Stop Service and hide public menus at all branches.
                            You can reactivate the restaurant at any time.
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        className="border-current/60 bg-red-500/5 text-red-800 hover:bg-red-500/15 hover:text-red-900 dark:text-red-300 dark:hover:text-red-200"
                        onClick={() => setOpen(true)}
                    >
                        <CirclePause /> Withdraw restaurant
                    </Button>
                </div>
            )}
            {open && (
                <AvailabilityDialog
                    target={{ action: withdrawn ? 'reactivate' : 'withdraw' }}
                    revision={review.revision}
                    requiresMfa={requiresMfa}
                    close={() => setOpen(false)}
                >
                    <div className="rounded-lg border bg-muted/40 px-4 text-sm wrap-anywhere">
                        <h3 className="py-3 font-semibold">
                            {currentTeam!.name}{' '}
                            <span className="font-normal text-muted-foreground">
                                /{currentTeam!.slug}
                            </span>
                        </h3>
                        <ul>
                            {branches.map((branch) => (
                                <li
                                    className="flex flex-wrap justify-between gap-x-3 border-t py-2"
                                    key={branch.slug}
                                >
                                    <span>
                                        {branch.name} /{branch.slug}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {branch.status}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                    {withdrawn ? (
                        <StaffReview review={review} />
                    ) : (
                        <div className="space-y-2 text-sm">
                            <h3 className="font-semibold">
                                Pending offers to cancel
                            </h3>
                            <p>
                                Invitations: {review.invitations} · Employee
                                reactivations: {review.reactivations}
                            </p>
                            <p className="text-muted-foreground">
                                Cancelled offers won’t return. Settings,
                                history, employees and roles stay on record. You
                                can remove access, but can’t grant new access
                                until you reactivate.
                            </p>
                        </div>
                    )}
                </AvailabilityDialog>
            )}
        </section>
    );
}

function StaffReview({ review }: { review: RestaurantReview }) {
    const closed = new Set(review.closedBranchIds);
    return (
        <section className="space-y-2 text-sm">
            <h3 className="font-semibold">
                Active staff ({review.employees.length})
            </h3>
            <p className="text-muted-foreground">
                Saved roles and delegation lists will apply again. To remove
                access first, cancel and go to Employees.
            </p>
            <ul className="divide-y rounded-lg border px-4">
                {review.employees.map((employee) => (
                    <li
                        key={employee.id}
                        className="grid gap-x-3 wrap-anywhere sm:grid-cols-[2fr_3fr]"
                    >
                        <p className="pt-3 font-medium sm:pb-3">
                            {employee.name}{' '}
                            <span className="font-normal text-muted-foreground">
                                {employee.owner ? 'Owner' : `#${employee.id}`}
                            </span>
                        </p>
                        <div className="min-w-0">
                            {employee.owner && (
                                <p className="pb-3 text-muted-foreground sm:pt-3">
                                    Protected owner access
                                </p>
                            )}
                            {!employee.owner && !employee.roles.length && (
                                <p className="pb-3 text-muted-foreground sm:pt-3">
                                    No roles assigned
                                </p>
                            )}
                            {employee.roles.map((role) => (
                                <RoleDetails
                                    key={role.id}
                                    role={role}
                                    closed={closed}
                                />
                            ))}
                            {employee.delegated.length > 0 && (
                                <div className="border-l-2 pl-3">
                                    <p className="text-muted-foreground">
                                        Delegation list
                                    </p>
                                    {employee.delegated.map((role) => (
                                        <RoleDetails
                                            key={role.id}
                                            role={role}
                                            closed={closed}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
            <p className="text-muted-foreground">
                Cancelled offers stay cancelled. Staff must sign in to Service
                or unlock a terminal again.
            </p>
        </section>
    );
}
