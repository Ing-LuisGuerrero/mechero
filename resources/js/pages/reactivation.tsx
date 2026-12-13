import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useState } from 'react';
import ReactivationRoles from '@/components/reactivation-roles';
import { RoleDetails, type Role } from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { employees } from '@/routes';
import { update } from '@/routes/reactivation';

type Props = {
    employee: string;
    membership: number;
    catalog: Role[];
    closedBranchIds: number[];
    previous: number[];
    status: string | null;
    pending: {
        role_ids: number[];
        expires_at: string;
        needs_replacement: boolean;
    } | null;
    revision: string;
    attempt: string;
};

export default function Reactivation({
    employee,
    membership,
    catalog,
    closedBranchIds,
    previous,
    status,
    pending,
    revision,
    attempt,
}: Props) {
    const {
        props: { currentTeam, dashboard, errors },
        flash,
    } = usePage();
    const [ids, setIds] = useState<number[]>([]);
    const [review, setReview] = useState(false);
    const [busy, setBusy] = useState(false);
    const roles = (selected: number[]) =>
        catalog.filter((role) => selected.includes(role.id));
    const closed = new Set(closedBranchIds);
    const unavailable = new Set(
        catalog
            .filter((role) =>
                Object.values(role.grants).some((grant) =>
                    grant.branches.some((branch) => closed.has(branch.id)),
                ),
            )
            .map((role) => role.id),
    );
    const needsReplacement =
        pending?.needs_replacement ||
        pending?.role_ids.some((id) => unavailable.has(id));
    const slug = currentTeam!.slug;
    function submit(action: 'send' | 'replace' | 'cancel' | 'resend') {
        router.visit(update([slug, membership]), {
            headers: { 'X-Dashboard-Context': dashboard!.binding },
            data: {
                action,
                attempt,
                revision,
                ...(action === 'send' || action === 'replace'
                    ? { roles: ids }
                    : {}),
            },
            preserveState: false,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    }
    return (
        <main className="w-full max-w-4xl space-y-6 p-6 wrap-anywhere md:p-10">
            <Head title="Employee reactivation" />
            <Link
                href={employees(slug)}
                className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"
            >
                <ChevronLeft className="size-4" /> Employees
            </Link>
            <header className="space-y-2">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam!.name} · Employee #{membership} · Inactive
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">
                    Reactivate {employee}
                </h1>
                <p className="text-sm text-muted-foreground">
                    Access stays off until {employee} accepts. Only the selected
                    roles will return. Delegation starts empty.
                </p>
            </header>
            {typeof flash.reactivation === 'string' && (
                <p role="status">{flash.reactivation}</p>
            )}
            {Object.values(errors)[0] && (
                <p role="alert" className="text-destructive">
                    {Object.values(errors)[0]}
                </p>
            )}
            {pending && !review && (
                <section className="space-y-3 rounded-xl border bg-card p-5">
                    <h2 className="font-semibold">Pending request</h2>
                    <p className="text-sm">
                        Expires {new Date(pending.expires_at).toLocaleString()}.
                        Resending or changing roles keeps this deadline.
                    </p>
                    {needsReplacement && (
                        <p
                            role="alert"
                            className="text-sm font-medium text-destructive"
                        >
                            A branch closed after this request was sent. Choose
                            replacement roles to let {employee} accept the
                            request.
                        </p>
                    )}
                    <ReactivationRoles roles={roles(pending.role_ids)} />
                    <div className="flex flex-wrap gap-3">
                        <Button
                            disabled={busy || needsReplacement}
                            onClick={() => submit('resend')}
                        >
                            Resend request
                        </Button>
                        <Button
                            disabled={busy}
                            variant="outline"
                            onClick={() => submit('cancel')}
                        >
                            Cancel request
                        </Button>
                    </div>
                </section>
            )}
            {!pending && status && (
                <p className="text-sm">Previous request: {status}.</p>
            )}
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <section className="space-y-3 rounded-xl border bg-card p-5">
                    <h2 className="font-semibold">
                        Previous roles · historical
                    </h2>
                    {previous.length ? (
                        <ReactivationRoles roles={roles(previous)} />
                    ) : (
                        <p className="text-sm">No previous roles.</p>
                    )}
                </section>
                <section className="space-y-3 rounded-xl border bg-card p-5">
                    <h2 className="font-semibold">
                        {pending ? 'Replacement roles' : 'Proposed roles'}
                    </h2>
                    {review ? (
                        <ReactivationRoles roles={roles(ids)} />
                    ) : (
                        <>
                            <p className="text-sm text-muted-foreground">
                                {catalog.length
                                    ? 'Choose the complete set. Select a role name to see permissions.'
                                    : 'Create a role in Roles before sending a request.'}
                            </p>
                            {catalog.map((role) => (
                                <div
                                    className="flex items-start gap-3 border-t"
                                    key={role.id}
                                >
                                    <input
                                        type="checkbox"
                                        className="mt-3.5 size-4 shrink-0 accent-primary"
                                        aria-label={`${role.name} #${role.id}`}
                                        disabled={
                                            unavailable.has(role.id) &&
                                            !ids.includes(role.id)
                                        }
                                        checked={ids.includes(role.id)}
                                        onChange={(e) =>
                                            setIds(
                                                e.target.checked
                                                    ? [...ids, role.id]
                                                    : ids.filter(
                                                          (id) =>
                                                              id !== role.id,
                                                      ),
                                            )
                                        }
                                    />
                                    <div>
                                        <RoleDetails role={role} />
                                        {unavailable.has(role.id) && (
                                            <p className="pb-3 text-sm text-muted-foreground">
                                                Unavailable: includes a closed
                                                branch.
                                            </p>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </>
                    )}
                </section>
            </div>
            {review && (
                <p className="text-sm">
                    {pending
                        ? `The employee must review the new set before ${new Date(pending.expires_at).toLocaleString()}.`
                        : 'We’ll email the employee a request valid for three days.'}
                </p>
            )}
            <div className="flex flex-wrap justify-end gap-3">
                {review ? (
                    <>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => setReview(false)}
                        >
                            Edit selection
                        </Button>
                        <Button
                            disabled={busy}
                            onClick={() => submit(pending ? 'replace' : 'send')}
                        >
                            {pending ? 'Replace roles' : 'Send request'}
                        </Button>
                    </>
                ) : (
                    <Button
                        disabled={
                            busy ||
                            !ids.length ||
                            ids.some((id) => unavailable.has(id))
                        }
                        onClick={() => setReview(true)}
                    >
                        Review roles
                    </Button>
                )}
            </div>
        </main>
    );
}
