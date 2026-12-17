import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useState } from 'react';
import PendingActionButton from '@/components/pending-action-button';
import {
    PermissionList,
    templateNames,
    type Role,
} from '@/components/role-details';
import ServiceMatrix, {
    type ServiceSources,
} from '@/components/service-matrix';
import { Button } from '@/components/ui/button';
import { Dialog, DialogTrigger } from '@/components/ui/dialog';
import { employees } from '@/routes';
import { assign, remove } from '@/routes/assignments';

type Assignment = Role & {
    assigned: boolean;
    removable: boolean;
    retainsAccess: boolean;
    floorWithoutEntry: string[];
};

export default function Assignments({
    employee,
    closedBranchIds,
    roles,
    serviceSources,
    revision,
}: {
    employee: { name: string; membership_id: number };
    closedBranchIds: number[];
    roles: Assignment[];
    serviceSources?: ServiceSources;
    revision: string;
}) {
    const {
        props: { currentTeam, dashboard, errors },
        flash,
    } = usePage();
    const [pending, setPending] = useState<number | null>(null);
    const [review, setReview] = useState<number | null>(null);
    const hasFloor = roles.some(
        (role) => role.assigned && role.grants['floor:view'],
    );
    const id = employee.membership_id;
    const closed = new Set(closedBranchIds);
    const slug = currentTeam!.slug;

    function change(role: Assignment) {
        const action = role.assigned ? remove : assign;
        router.visit(action([slug, id, role.id]), {
            data: { revision },
            headers: { 'X-Dashboard-Context': dashboard!.binding },
            onStart: () => setPending(role.id),
            onFinish: () => {
                setPending(null);
                setReview(null);
            },
        });
    }

    function actions(role: Assignment) {
        if (role.assigned && !role.removable) return null;
        const required = hasFloor || role.template === 'custom_service';
        const reviewing = review === role.id;
        const warning = role.floorWithoutEntry.length > 0 && (
            <p
                role="alert"
                className="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
            >
                {employee.name} would have View floor without Service entry at{' '}
                {role.floorWithoutEntry.join(', ')}. You can still confirm this
                change.
            </p>
        );
        const trigger = (
            <Button
                disabled={pending !== null}
                variant={role.assigned || !required ? 'outline' : 'default'}
                onClick={serviceSources ? undefined : () => setReview(role.id)}
            >
                {!required
                    ? 'Preview Service access'
                    : role.assigned
                      ? 'Review removal'
                      : 'Review assignment'}
            </Button>
        );
        const confirm = (
            <PendingActionButton
                processing={pending === role.id}
                disabled={pending !== null || (review !== null && !reviewing)}
                variant={
                    role.assigned && !(reviewing && serviceSources)
                        ? 'outline'
                        : 'default'
                }
                onClick={() => change(role)}
                pendingLabel={role.assigned ? 'Removing…' : 'Assigning…'}
                status={role.assigned ? 'Removing role' : 'Assigning role'}
            >
                {role.assigned ? 'Remove role' : 'Assign role'}
            </PendingActionButton>
        );
        const cancel = (
            <Button
                disabled={pending !== null}
                variant="ghost"
                onClick={() => setReview(null)}
            >
                Cancel
            </Button>
        );
        if (!serviceSources) {
            if (required && !reviewing) return trigger;
            return (
                <>
                    {reviewing && warning}
                    <div className="flex flex-wrap gap-2">
                        {confirm}
                        {reviewing && cancel}
                    </div>
                </>
            );
        }
        return (
            <div className="flex flex-wrap gap-2">
                <Dialog
                    open={reviewing}
                    onOpenChange={(open) => {
                        if (pending === null) setReview(open ? role.id : null);
                    }}
                >
                    <DialogTrigger asChild>{trigger}</DialogTrigger>
                    {reviewing && (
                        <ServiceMatrix
                            branches={serviceSources}
                            employee={employee}
                            closed={closed}
                            roles={roles.filter((item) => item.assigned)}
                            change={role}
                            warning={warning}
                        >
                            {cancel}
                            {confirm}
                        </ServiceMatrix>
                    )}
                </Dialog>
                {!required && !reviewing && confirm}
            </div>
        );
    }

    return (
        <main className="w-full max-w-4xl space-y-6 p-6 md:p-10">
            <Head title="Manage roles" />
            <Link
                className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"
                href={employees(slug)}
            >
                <ChevronLeft className="size-4" /> Employees
            </Link>
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam!.name} · Manage roles · Employee #{id}
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">
                    {employee.name}
                </h1>
                <p className="text-sm text-muted-foreground">
                    {dashboard!.readOnly
                        ? 'This restaurant is withdrawn. You can only remove roles.'
                        : 'Changes take effect immediately. To replace a role, assign the new one first.'}
                </p>
            </header>
            {errors.assignment ? (
                <p role="alert" className="text-sm text-destructive">
                    {errors.assignment}
                </p>
            ) : (
                (flash.roleAssigned === id || flash.roleRemoved === id) && (
                    <p role="status" className="text-sm font-medium">
                        {flash.roleAssigned === id
                            ? 'Role assigned.'
                            : 'Role removed.'}
                    </p>
                )
            )}
            {[true, false].map((assigned) => {
                const group = roles.filter(
                    (role) => role.assigned === assigned,
                );
                if (!assigned && dashboard!.readOnly) return null;
                const title = assigned ? 'Assigned roles' : 'Available roles';
                return (
                    <section key={title} className="space-y-3">
                        <h2 className="text-lg font-semibold">{title}</h2>
                        <div className="divide-y rounded-xl border bg-card">
                            {!group.length && (
                                <p className="p-5 text-sm text-muted-foreground">
                                    {assigned
                                        ? 'No assigned roles.'
                                        : 'No roles available to assign.'}
                                </p>
                            )}
                            {group.map((role) => (
                                <article
                                    key={role.id}
                                    className="space-y-3 p-5 wrap-anywhere"
                                >
                                    <div>
                                        <h3 className="font-medium">
                                            {role.name} #{role.id}
                                        </h3>
                                        <p className="text-sm text-muted-foreground">
                                            {templateNames[role.template]}
                                        </p>
                                    </div>
                                    <PermissionList
                                        role={role}
                                        closed={closed}
                                    />
                                    {role.retainsAccess && (
                                        <p className="text-sm">
                                            This employee will still have access
                                            through another role.
                                        </p>
                                    )}
                                    {actions(role)}
                                </article>
                            ))}
                        </div>
                    </section>
                );
            })}
        </main>
    );
}
