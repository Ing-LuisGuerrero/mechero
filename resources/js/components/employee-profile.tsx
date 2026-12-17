import { Link, usePage } from '@inertiajs/react';
import {
    Check,
    ChevronDown,
    CirclePause,
    Clock3,
    Ellipsis,
    KeyRound,
    MapPin,
    RotateCcw,
    ShieldCheck,
    StickyNote,
    Store,
    UserRoundMinus,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    EmployeeIdentity,
    EmploymentStatus,
    type Employee,
} from '@/components/employee-identity';
import {
    roleIcons,
    roleScopes,
    templateNames,
    type Role,
} from '@/components/role-details';
import ServiceMatrix, { ServiceSummary } from '@/components/service-matrix';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogTrigger } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useIsMobile } from '@/hooks/use-mobile';
import { ownerNote } from '@/routes';
import { edit as assignments } from '@/routes/assignments';
import { review as deactivate } from '@/routes/deactivation';
import { edit as delegation } from '@/routes/delegation';
import { edit as reactivate } from '@/routes/reactivation';
import { review as terminate } from '@/routes/termination';

const actionClass =
    'h-10 rounded-lg border-border/80 bg-card text-[13px] shadow-none first:border-primary/40 first:text-primary hover:bg-muted/40 has-[>svg]:px-2.5 pointer-coarse:h-11';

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
        <>
            <Button
                variant="outline"
                className={actionClass}
                aria-expanded={open}
                onClick={() => {
                    setText('');
                    setOpen(!open);
                }}
            >
                <StickyNote />
                {open ? 'Hide owner note' : 'View owner note'}
                <span className="sr-only"> for {employee.name}</span>
            </Button>
            {open && (
                <p
                    role="status"
                    className="order-last basis-full rounded-md bg-muted/50 p-3 text-sm wrap-anywhere whitespace-pre-wrap"
                >
                    {text || 'Loading…'}
                </p>
            )}
        </>
    );
}

function AssignedRole({
    role,
    closed,
    historical,
    expanded,
}: {
    role: Role;
    closed: ReadonlySet<number>;
    historical: boolean;
    expanded: boolean;
}) {
    const Icon = roleIcons[role.template];
    return (
        <details
            open={expanded}
            className="group overflow-clip rounded-xl border border-border/60 wrap-anywhere"
        >
            <summary className="flex min-h-18 cursor-pointer items-center gap-3 px-3.5 py-3 group-open:bg-background/60 hover:bg-muted/40 focus-visible:outline-2 focus-visible:-outline-offset-2 [&::-webkit-details-marker]:hidden">
                <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-muted/50 text-muted-foreground">
                    <Icon className="size-[18px]" />
                </span>
                <span className="flex-1 text-[15px] font-semibold">
                    {role.name}{' '}
                    <span className="text-xs font-normal text-muted-foreground">
                        #{role.id}
                    </span>
                    <span className="block text-[13px] font-normal text-muted-foreground">
                        {templateNames[role.template]}
                    </span>
                </span>
                <ChevronDown className="size-4 shrink-0 text-muted-foreground group-open:rotate-180" />
            </summary>
            {roleScopes(role, closed).map(
                ({ key, scope, label, permissions }) => (
                    <div
                        key={key}
                        className="space-y-2 border-t border-border/60 px-4 py-3.5"
                    >
                        <h4 className="flex items-center gap-2 text-xs font-semibold text-muted-foreground">
                            {scope === 'restaurant' ? (
                                <Store className="size-3.5 shrink-0" />
                            ) : (
                                <MapPin className="size-3.5 shrink-0" />
                            )}
                            {label}
                        </h4>
                        <ul className="grid gap-2 text-[13px]">
                            {permissions.map((permission) => (
                                <li
                                    key={permission}
                                    className="flex items-center gap-2"
                                >
                                    {historical ? (
                                        <Clock3 className="size-3.5 text-muted-foreground" />
                                    ) : (
                                        <Check className="size-3.5 text-emerald-800 dark:text-emerald-400" />
                                    )}
                                    {permission}
                                </li>
                            ))}
                        </ul>
                    </div>
                ),
            )}
        </details>
    );
}

export default function EmployeeProfile({
    employee,
    owner,
    canAssign,
    canDelegate,
    canManageEmployment,
    closed,
}: {
    employee: Employee;
    owner: boolean;
    canAssign: boolean;
    canDelegate: boolean;
    canManageEmployment: boolean;
    closed: ReadonlySet<number>;
}) {
    const { currentTeam, dashboard } = usePage().props;
    const isMobile = useIsMobile();
    const id = employee.membership_id;
    const target: [string, number] = [currentTeam!.slug, id];
    const label = `${employee.name}, employee #${id}`;
    const historical = employee.role_state === 'historical';
    const lifecycle = canManageEmployment && !owner;
    const actions = lifecycle && employee.status !== 'terminated' && (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="outline"
                    size="icon"
                    aria-label={`Actions for ${label}`}
                    className="size-10 shrink-0 rounded-lg border-border/80 bg-card shadow-none pointer-coarse:size-11"
                >
                    <Ellipsis />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                collisionPadding={12}
                className="w-60 rounded-xl p-1.5"
            >
                <DropdownMenuLabel className="text-xs wrap-anywhere text-muted-foreground">
                    {employee.name} · #{id}
                </DropdownMenuLabel>
                {employee.status === 'active' && (
                    <DropdownMenuItem
                        asChild
                        className="pointer-coarse:min-h-11"
                    >
                        <Link href={deactivate(target)}>
                            <CirclePause /> Deactivate
                        </Link>
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem
                    asChild
                    variant="destructive"
                    className="pointer-coarse:min-h-11"
                >
                    <Link href={terminate(target)}>
                        <UserRoundMinus /> Terminate employment
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <div className="space-y-5 p-5 @max-[23rem]/profile:p-4 @min-[26rem]/profile:p-6">
            <div className="flex items-center justify-between gap-2">
                <EmployeeIdentity employee={employee} owner={owner} profile>
                    <span className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                        <EmploymentStatus status={employee.status} />
                        <span>
                            {isMobile ? `${currentTeam!.name} · ` : 'Employee '}
                            #{id}
                        </span>
                    </span>
                </EmployeeIdentity>
                {isMobile && actions}
            </div>
            {(canAssign || canDelegate || lifecycle) && (
                <div className="flex flex-wrap items-center gap-2">
                    {canAssign && (
                        <Button
                            asChild
                            variant="outline"
                            className={actionClass}
                        >
                            <Link
                                aria-label={`Manage roles for ${label}`}
                                href={assignments(target)}
                            >
                                <ShieldCheck /> Manage roles
                            </Link>
                        </Button>
                    )}
                    {canDelegate && (
                        <Button
                            asChild
                            variant="outline"
                            className={actionClass}
                        >
                            <Link
                                aria-label={`Delegation list for ${label}`}
                                href={delegation(target)}
                            >
                                <KeyRound className="@max-[25rem]/profile:hidden" />{' '}
                                Delegation list
                            </Link>
                        </Button>
                    )}
                    {lifecycle &&
                        employee.status === 'inactive' &&
                        !dashboard!.readOnly && (
                            <Button
                                asChild
                                variant="outline"
                                className={actionClass}
                            >
                                <Link
                                    aria-label={`Reactivation for ${label}`}
                                    href={reactivate(target)}
                                >
                                    <RotateCcw /> Reactivate
                                </Link>
                            </Button>
                        )}
                    {lifecycle && historical && (
                        <OwnerNote
                            key={`${dashboard!.binding}:${employee.status}`}
                            employee={employee}
                        />
                    )}
                    {!isMobile && actions}
                </div>
            )}
            {employee.serviceSources && (
                <ServiceSummary
                    branches={employee.serviceSources}
                    closed={closed}
                >
                    <Dialog>
                        <DialogTrigger asChild>
                            <Button
                                variant="link"
                                className="h-11 px-0 text-[13px]"
                            >
                                View permissions
                            </Button>
                        </DialogTrigger>
                        <ServiceMatrix
                            employee={employee}
                            branches={employee.serviceSources}
                            roles={employee.roles}
                            closed={closed}
                        >
                            <DialogClose asChild>
                                <Button variant="outline" className="h-11">
                                    Back to profile
                                </Button>
                            </DialogClose>
                            {canAssign && (
                                <Button asChild className="h-11">
                                    <Link href={assignments(target)}>
                                        Manage roles
                                    </Link>
                                </Button>
                            )}
                        </ServiceMatrix>
                    </Dialog>
                </ServiceSummary>
            )}
            <section className="space-y-3 border-t border-border/60 pt-5">
                <h3 className="flex items-center gap-2 font-semibold tracking-tight">
                    {historical ? 'Previous roles' : 'Assigned roles'}
                    <span className="rounded-md bg-muted/60 px-1.5 text-xs/5 text-muted-foreground">
                        {employee.roles.length}
                    </span>
                </h3>
                {(owner || historical) && (
                    <p className="rounded-lg bg-muted/40 p-3 text-[13px] text-muted-foreground">
                        <strong className="block font-semibold text-foreground">
                            {owner ? 'Restaurant owner' : 'No current access'}
                        </strong>
                        {owner
                            ? 'Owner access does not depend on assigned roles.'
                            : 'Historical roles are shown for reference only.'}
                    </p>
                )}
                {!employee.roles.length && !owner && !historical && (
                    <p className="text-sm text-muted-foreground">
                        No assigned roles
                    </p>
                )}
                {employee.roles.map((role, index) => (
                    <AssignedRole
                        key={role.id}
                        role={role}
                        closed={closed}
                        historical={historical}
                        expanded={index === 0}
                    />
                ))}
            </section>
        </div>
    );
}
