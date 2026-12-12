import { Head, Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ownerNote } from '@/routes';
import { RoleDetails, type Role } from '@/components/role-details';
import { Badge } from '@/components/ui/badge';
import { edit as assignments } from '@/routes/assignments';
import { review } from '@/routes/deactivation';
import { edit } from '@/routes/delegation';
import { index as invitations } from '@/routes/employee-invitations';
import { edit as reactivate } from '@/routes/reactivation';
import { review as terminate } from '@/routes/termination';

type Employee = {
    membership_id: number;
    name: string;
    status: 'active' | 'inactive' | 'terminated';
    role_state: 'current' | 'historical';
    roles: Role[];
};

function OwnerNote({ employee }: { employee: Employee }) {
    const { currentTeam, dashboard } = usePage().props;
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const url = ownerNote.url([currentTeam!.slug, employee.membership_id]);
    const binding = dashboard!.binding;

    useEffect(() => {
        if (!open) return;
        const controller = new AbortController();
        const hide = () => {
            controller.abort();
            setText('');
            setOpen(false);
        };
        document.addEventListener('visibilitychange', hide);
        fetch(url, {
            headers: {
                'X-Dashboard-Context': binding,
                Accept: 'application/json',
            },
            redirect: 'error',
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) throw new Error();
                const { note } = await response.json();
                if (!controller.signal.aborted)
                    setText(note ?? 'No note for this change.');
            })
            .catch(() => {
                if (!controller.signal.aborted)
                    setText('Note unavailable. Refresh the employee list.');
            });
        return () => {
            controller.abort();
            document.removeEventListener('visibilitychange', hide);
        };
    }, [open, url, binding]);

    return (
        <div className="basis-full text-sm">
            <button
                type="button"
                className="font-medium underline underline-offset-4"
                aria-expanded={open}
                onClick={() => {
                    setText('');
                    setOpen(!open);
                }}
            >
                {open ? 'Hide owner note' : 'View owner note'}
                <span className="sr-only"> for {employee.name}</span>
            </button>
            {open && (
                <p
                    role="status"
                    className="mt-2 rounded-md bg-muted p-3 wrap-anywhere whitespace-pre-wrap"
                >
                    {text || 'Loading…'}
                </p>
            )}
        </div>
    );
}

export default function Employees({
    employees,
    closedBranchIds,
    assignmentTargets,
    delegationTargets,
    ownerMembership,
}: {
    ownerMembership: number | null;
    employees: Employee[];
    closedBranchIds: number[];
    assignmentTargets: number[];
    delegationTargets: number[];
}) {
    const { currentTeam, dashboard, errors } = usePage().props;
    const closed = new Set(closedBranchIds);
    return (
        <main className="w-full max-w-4xl space-y-6 p-6 md:p-10">
            <Head title="Employees" />
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam?.name}
                </p>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Employees
                    </h1>
                    {dashboard?.invitations && (
                        <Link
                            className="text-sm font-medium underline underline-offset-4"
                            href={invitations(currentTeam!.slug)}
                        >
                            Employee invitations
                        </Link>
                    )}
                </div>
                <p className="text-sm text-muted-foreground">
                    Select an assigned role to see its permissions and scope.
                </p>
            </header>
            {(errors.delegation || errors.assignment || errors.employment) && (
                <p role="alert" className="text-sm text-destructive">
                    {errors.delegation ||
                        errors.assignment ||
                        errors.employment}
                </p>
            )}
            <ul className="divide-y rounded-xl border bg-card">
                {employees.map((employee) => (
                    <li
                        key={employee.membership_id}
                        className="grid gap-x-6 px-5 py-3 sm:grid-cols-[2fr_3fr]"
                    >
                        <div className="flex flex-wrap items-center gap-2 self-start py-3">
                            <h2 className="font-medium wrap-anywhere">
                                {employee.name}
                            </h2>
                            <Badge
                                className="capitalize"
                                variant={
                                    employee.status === 'active'
                                        ? 'secondary'
                                        : 'outline'
                                }
                            >
                                {employee.status}
                            </Badge>
                            {ownerMembership !== null &&
                                ownerMembership !== employee.membership_id &&
                                employee.status !== 'active' && (
                                    <OwnerNote
                                        key={`${dashboard!.binding}:${employee.status}`}
                                        employee={employee}
                                    />
                                )}
                            {assignmentTargets.includes(
                                employee.membership_id,
                            ) && (
                                <Link
                                    aria-label={`Manage roles for ${employee.name}, employee #${employee.membership_id}`}
                                    className="basis-full text-sm font-medium underline underline-offset-4"
                                    href={assignments([
                                        currentTeam!.slug,
                                        employee.membership_id,
                                    ])}
                                >
                                    Manage roles · #{employee.membership_id}
                                </Link>
                            )}
                            {delegationTargets.includes(
                                employee.membership_id,
                            ) && (
                                <Link
                                    aria-label={`Delegation list for ${employee.name}, employee #${employee.membership_id}`}
                                    className="basis-full text-sm font-medium underline underline-offset-4"
                                    href={edit([
                                        currentTeam!.slug,
                                        employee.membership_id,
                                    ])}
                                >
                                    Delegation list · #{employee.membership_id}
                                </Link>
                            )}
                            {ownerMembership !== null &&
                                ownerMembership !== employee.membership_id &&
                                employee.status !== 'terminated' && (
                                    <div className="flex basis-full flex-wrap gap-x-4 gap-y-2 text-sm font-medium text-destructive">
                                        {employee.status === 'inactive' &&
                                            !dashboard?.readOnly && (
                                                <Link
                                                    className="text-foreground underline underline-offset-4"
                                                    aria-label={`Reactivation for ${employee.name}, employee #${employee.membership_id}`}
                                                    href={reactivate([
                                                        currentTeam!.slug,
                                                        employee.membership_id,
                                                    ])}
                                                >
                                                    Reactivation
                                                </Link>
                                            )}
                                        {employee.status === 'active' && (
                                            <Link
                                                className="underline underline-offset-4"
                                                aria-label={`Deactivate ${employee.name}, employee #${employee.membership_id}`}
                                                href={review([
                                                    currentTeam!.slug,
                                                    employee.membership_id,
                                                ])}
                                            >
                                                Deactivate
                                            </Link>
                                        )}
                                        <Link
                                            className="underline underline-offset-4"
                                            aria-label={`Terminate employment for ${employee.name}, employee #${employee.membership_id}`}
                                            href={terminate([
                                                currentTeam!.slug,
                                                employee.membership_id,
                                            ])}
                                        >
                                            Terminate employment
                                        </Link>
                                    </div>
                                )}
                        </div>
                        <div className="min-w-0">
                            {!employee.roles.length ? (
                                <p className="py-3 text-sm text-muted-foreground">
                                    No assigned roles
                                </p>
                            ) : (
                                <>
                                    {employee.role_state === 'historical' && (
                                        <p className="pt-3 text-sm font-medium">
                                            Historical roles · No current access
                                        </p>
                                    )}
                                    {employee.roles.map((role) => (
                                        <RoleDetails
                                            key={role.id}
                                            role={role}
                                            closed={closed}
                                        />
                                    ))}
                                </>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </main>
    );
}
