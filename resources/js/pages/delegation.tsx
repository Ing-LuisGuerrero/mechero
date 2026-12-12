import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import PendingActionButton from '@/components/pending-action-button';
import {
    PermissionList,
    templateNames,
    type Role,
} from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { employees, roles as catalog } from '@/routes';
import { update } from '@/routes/delegation';

type Props = {
    administrator: { membership_id: number; name: string };
    selected: number[];
    revision: string;
    roles: (Role & { protected: boolean; removalOnly: boolean })[];
};

export default function Delegation({
    administrator,
    selected,
    revision,
    roles,
}: Props) {
    const {
        props: { currentTeam, dashboard, errors },
        flash,
    } = usePage();
    const slug = currentTeam!.slug;
    const form = useForm({ revision, roles: selected });
    const locked = dashboard!.readOnly || form.processing;
    const count = form.data.roles.length;
    const error = Object.values(errors)[0];
    const protectedSelection = roles.some(
        (role) => role.protected && form.data.roles.includes(role.id),
    );

    function toggle(id: number) {
        form.setData(
            'roles',
            form.data.roles.includes(id)
                ? form.data.roles.filter((value) => value !== id)
                : [...form.data.roles, id].sort((a, b) => a - b),
        );
    }

    return (
        <main className="w-full max-w-4xl space-y-6 p-6 md:p-10">
            <Head title="Delegation list" />
            <Link
                className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"
                href={employees(slug)}
            >
                <ChevronLeft className="size-4" />
                Employees
            </Link>
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam!.name} · Delegation list · Employee #
                    {administrator.membership_id}
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">
                    {administrator.name}
                </h1>
                <p className="max-w-2xl text-sm text-muted-foreground">
                    Choose the roles this administrator may assign, remove or
                    include in invitations. They still need permission for each
                    action. Saving the list doesn’t assign any roles or change
                    existing assignments.
                </p>
            </header>
            {dashboard!.readOnly && <p>This restaurant is read-only.</p>}
            {!form.isDirty &&
                (error ? (
                    <p role="alert" className="text-sm text-destructive">
                        {error} The saved list is shown below.
                    </p>
                ) : (
                    flash.delegationSaved === administrator.membership_id && (
                        <p role="status" className="text-sm font-medium">
                            Delegation list saved.
                        </p>
                    )
                ))}
            {!roles.length ? (
                <p className="rounded-xl border bg-card p-5 text-sm">
                    No roles are available to delegate.{' '}
                    <Link className="underline" href={catalog(slug)}>
                        View roles
                    </Link>
                </p>
            ) : (
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.put(
                            update.url([slug, administrator.membership_id]),
                            {
                                headers: {
                                    'X-Dashboard-Context': dashboard!.binding,
                                },
                                preserveState: false,
                            },
                        );
                    }}
                >
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="font-semibold" aria-live="polite">
                            {count
                                ? `${count} of ${roles.length} selected`
                                : 'No roles selected'}
                        </h2>
                        {!dashboard!.readOnly && (
                            <Button
                                type="button"
                                variant="ghost"
                                disabled={!count || form.processing}
                                onClick={() => form.setData('roles', [])}
                            >
                                Clear selection
                            </Button>
                        )}
                    </div>
                    <div className="divide-y rounded-xl border bg-card px-5">
                        {roles.map((role) => (
                            <div key={role.id} className="space-y-3 py-4">
                                <label className="flex items-center gap-3 font-medium wrap-anywhere">
                                    <Checkbox
                                        checked={form.data.roles.includes(
                                            role.id,
                                        )}
                                        disabled={
                                            locked ||
                                            (role.protected &&
                                                !form.data.roles.includes(
                                                    role.id,
                                                ))
                                        }
                                        onCheckedChange={() => toggle(role.id)}
                                    />
                                    <span>
                                        {role.name}{' '}
                                        <span className="text-sm font-normal text-muted-foreground">
                                            #{role.id} ·{' '}
                                            {templateNames[role.template]}
                                        </span>
                                    </span>
                                </label>
                                {role.protected && (
                                    <p className="text-sm">
                                        Only the owner can grant this role.
                                        Remove it from this list before saving.
                                    </p>
                                )}
                                {role.removalOnly && (
                                    <p className="text-sm">
                                        <strong>Removal only.</strong> A branch
                                        named in this role has permanently
                                        closed. You can delegate removal of
                                        existing assignments, but not new
                                        assignments or invitations.
                                    </p>
                                )}
                                <PermissionList role={role} />
                            </div>
                        ))}
                    </div>
                    {!dashboard!.readOnly && (
                        <div className="flex flex-wrap gap-2">
                            <PendingActionButton
                                type="submit"
                                processing={form.processing}
                                disabled={!form.isDirty || protectedSelection}
                                pendingLabel="Saving…"
                                status="Saving delegation list"
                            >
                                Save changes
                            </PendingActionButton>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={!form.isDirty || form.processing}
                                onClick={() => form.reset()}
                            >
                                Discard changes
                            </Button>
                        </div>
                    )}
                </form>
            )}
        </main>
    );
}
