import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowDownAZ,
    ArrowUpDown,
    ArrowUpZA,
    ChevronLeft,
    ChevronRight,
    Clock3,
    Mail,
    Search,
    ShieldCheck,
    UserRoundPlus,
    X,
} from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import {
    EmployeeIdentity,
    EmploymentStatus,
    type Employee,
} from '@/components/employee-identity';
import EmployeeProfile from '@/components/employee-profile';
import { roleIcons, roleScopes } from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';
import { index as invitations } from '@/routes/employee-invitations';

type Props = {
    employees: Employee[];
    closedBranchIds: number[];
    assignmentTargets: number[];
    delegationTargets: number[];
    reactivationTargets: number[];
    ownerMembership: number | null;
    canManageEmployment: boolean;
    canInvite: boolean;
};

const statuses = ['all', 'active', 'inactive', 'terminated'] as const;

function normalize(text: string) {
    return text.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '');
}

const columns =
    'grid grid-cols-[minmax(0,1fr)_auto_1rem] items-center gap-2 px-3 @xl/directory:grid-cols-[max(10.5rem,26%)_max(6.5rem,17%)_1fr_minmax(0,var(--scope-width,0fr))_1.5rem] @xl/directory:gap-3 @xl/directory:px-4 @4xl/directory:[--scope-width:1.15fr] motion-safe:transition-[grid-template-columns]';

const scopeColumn =
    'overflow-clip text-muted-foreground @max-4xl/directory:hidden @max-4xl/directory:opacity-0 motion-safe:transition-[opacity,display] motion-safe:transition-discrete motion-safe:duration-100 starting:opacity-0';

function EmployeeRoles({
    employee,
    owner,
    closed,
}: {
    employee: Employee;
    owner: boolean;
    closed: ReadonlySet<number>;
}) {
    const historical = employee.role_state === 'historical';
    return (
        <span className="col-span-2 hidden grid-cols-subgrid gap-y-1 text-[13px] wrap-anywhere @xl/directory:grid">
            {!employee.roles.length && (
                <>
                    <span className="text-muted-foreground">
                        {historical ? 'No previous roles' : 'No assigned roles'}
                    </span>
                    <span className={scopeColumn}>
                        <span className="block min-w-44">
                            {owner ? 'Owner access' : 'No current access'}
                        </span>
                    </span>
                </>
            )}
            {employee.roles.map((role, index) => {
                const Icon = historical ? Clock3 : roleIcons[role.template];
                return (
                    <span
                        key={role.id}
                        className="col-span-full grid grid-cols-subgrid"
                    >
                        <span
                            className={cn(
                                'flex items-start gap-1.5',
                                historical && 'text-muted-foreground',
                            )}
                        >
                            <Icon className="mt-0.5 size-3.5 shrink-0 text-muted-foreground" />
                            <span>
                                {historical && 'Past: '}
                                {role.name}
                            </span>
                        </span>
                        <span className={scopeColumn}>
                            <span className="block min-w-44">
                                {historical
                                    ? index === 0 && 'No current access'
                                    : roleScopes(role, closed)
                                          .map((group) =>
                                              group.scope === 'all_branches'
                                                  ? 'All branches'
                                                  : group.label,
                                          )
                                          .join(' · ')}
                            </span>
                        </span>
                    </span>
                );
            })}
        </span>
    );
}

export default function Employees({
    employees,
    closedBranchIds,
    assignmentTargets,
    delegationTargets,
    reactivationTargets,
    ownerMembership,
    canManageEmployment,
    canInvite,
}: Props) {
    const { currentTeam, dashboard, errors } = usePage().props;
    const isMobile = useIsMobile();
    const [query, setQuery] = useState('');
    const [status, setStatus] = useState<(typeof statuses)[number]>('all');
    const [roleId, setRoleId] = useState('all');
    const [order, setOrder] = useState<'asc' | 'desc' | null>(null);
    const [selection, setSelection] = useState<number | null>(null);
    const [closing, setClosing] = useState(false);
    const [fitsBesideTable, setFitsBesideTable] = useState(false);
    const overlay = !isMobile && !fitsBesideTable;
    const workspace = useRef<HTMLDivElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    const search = useRef<HTMLInputElement>(null);
    const profile = useRef<HTMLElement>(null);
    const closed = new Set(closedBranchIds);
    const roles = new Map(
        employees.flatMap((employee) =>
            employee.roles.map((role) => [role.id, role.name] as const),
        ),
    );
    const term = normalize(query.trim());
    const matches = employees.filter((employee) => {
        if (
            roleId !== 'all' &&
            !employee.roles.some((role) => String(role.id) === roleId)
        )
            return false;
        const fields = [
            employee.name,
            `#${employee.membership_id}`,
            ...employee.roles.map((role) => role.name),
        ];
        if (employee.membership_id === ownerMembership) fields.push('Owner');
        return !term || normalize(fields.join(' ')).includes(term);
    });
    const results = matches.filter(
        (employee) => status === 'all' || employee.status === status,
    );
    if (order) {
        results.sort(
            (a, b) => (order === 'asc' ? 1 : -1) * a.name.localeCompare(b.name),
        );
    }
    const index = results.findIndex(
        (employee) => employee.membership_id === selection,
    );
    const selected = results[index];
    if (selection !== null && !selected) setSelection(null);
    const open = !!selected && !closing;

    useLayoutEffect(() => {
        const observer = new ResizeObserver(([entry]) => {
            // Leave 36rem for the table, 22rem for the profile and room for a scrollbar.
            const rem = parseFloat(
                getComputedStyle(document.documentElement).fontSize,
            );
            setFitsBesideTable(entry.contentRect.width >= 60 * rem);
        });
        observer.observe(workspace.current!);
        return () => observer.disconnect();
    }, []);

    useLayoutEffect(() => {
        if (!open || !profile.current) return;
        profile.current.scrollTop = 0;
        if (
            !profile.current.contains(document.activeElement) ||
            document.activeElement?.matches(':disabled')
        )
            profile.current.focus();
        document
            .getElementById(`employee-${selection}`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [selection, open, overlay, isMobile]);

    useLayoutEffect(() => {
        if (!closing) return;
        // Unmount after the slide finishes, or immediately with reduced motion.
        let cancelled = false;
        const animations = panel.current?.getAnimations() ?? [];
        void Promise.allSettled(
            animations.map((animation) => animation.finished),
        ).then(() => {
            if (cancelled) return;
            setClosing(false);
            setSelection(null);
            if (
                document.activeElement === document.body ||
                panel.current?.contains(document.activeElement)
            ) {
                document.getElementById(`employee-${selection}`)?.focus();
            }
        });
        return () => {
            cancelled = true;
        };
    }, [closing, selection]);

    function sort() {
        setOrder(order === 'asc' ? 'desc' : 'asc');
    }

    const error = errors.delegation || errors.assignment || errors.employment;
    const SortIcon = order === 'asc' ? ArrowUpZA : ArrowDownAZ;
    const details = selected && (
        <aside
            ref={profile}
            aria-label="Employee profile"
            tabIndex={-1}
            className="@container/profile h-full overflow-y-auto overscroll-contain bg-card text-sm outline-none max-md:motion-safe:animate-in max-md:motion-safe:duration-200 max-md:motion-safe:fade-in max-md:motion-safe:slide-in-from-right-8"
        >
            <header className="sticky top-0 z-10 flex min-h-16 items-center justify-between gap-1 border-b border-border/60 bg-card px-3 md:px-5">
                {overlay ? (
                    <SheetTitle className="text-sm">
                        Employee profile
                    </SheetTitle>
                ) : isMobile ? (
                    <Button
                        variant="ghost"
                        className="h-11 gap-1 px-1 text-primary"
                        onClick={() => setClosing(true)}
                    >
                        <ChevronLeft /> Employees
                    </Button>
                ) : (
                    <span className="font-semibold">Employee profile</span>
                )}
                <div className="flex items-center">
                    <span
                        aria-live="polite"
                        className="mr-2 text-xs text-muted-foreground"
                    >
                        <span className="sr-only">{selected.name}, </span>
                        {index + 1} of {results.length}
                    </span>
                    <Button
                        variant="ghost"
                        size="icon"
                        className="size-11 md:pointer-fine:size-9"
                        aria-label="Previous employee"
                        disabled={index === 0}
                        onClick={() =>
                            setSelection(results[index - 1].membership_id)
                        }
                    >
                        <ChevronLeft />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        className="size-11 md:pointer-fine:size-9"
                        aria-label="Next employee"
                        disabled={index === results.length - 1}
                        onClick={() =>
                            setSelection(results[index + 1].membership_id)
                        }
                    >
                        <ChevronRight />
                    </Button>
                    {!isMobile && (
                        <>
                            <span className="mx-1 h-4 border-l" />
                            <Button
                                variant="ghost"
                                size="icon"
                                className="pointer-coarse:size-11"
                                aria-label="Close profile"
                                onClick={() => setClosing(true)}
                            >
                                <X />
                            </Button>
                        </>
                    )}
                </div>
            </header>
            <EmployeeProfile
                key={selected.membership_id}
                employee={selected}
                owner={selection === ownerMembership}
                closed={closed}
                canAssign={assignmentTargets.includes(selected.membership_id)}
                canDelegate={delegationTargets.includes(selected.membership_id)}
                canReactivate={reactivationTargets.includes(
                    selected.membership_id,
                )}
                canManageEmployment={canManageEmployment}
            />
        </aside>
    );
    return (
        <div
            ref={workspace}
            className="flex h-[calc(100dvh-4rem)] overflow-clip text-sm"
            onKeyDown={(event) => {
                if (
                    event.key === 'Escape' &&
                    open &&
                    !event.defaultPrevented &&
                    event.target instanceof Node &&
                    event.currentTarget.contains(event.target)
                )
                    setClosing(true);
            }}
        >
            <Head title="Employees" />
            <section
                aria-label="Employee directory"
                className={cn(
                    '@container/directory min-w-0 flex-1 overflow-y-auto',
                    open && isMobile && 'hidden',
                )}
            >
                <div className="mx-auto max-w-7xl p-4 @xl/directory:p-[clamp(1.75rem,3.3cqw,2.25rem)]">
                    <header className="mb-4 flex items-center justify-between gap-3 @xl/directory:mb-6">
                        <div className="min-w-0 space-y-1 wrap-anywhere">
                            <p className="flex items-center gap-1.5 text-[13px] font-semibold text-muted-foreground">
                                <AppLogoIcon className="size-4 shrink-0 text-primary" />
                                {currentTeam!.name}
                            </p>
                            <h1 className="text-[27px] leading-tight font-semibold tracking-[-.045em] @xl/directory:text-[32px]">
                                Employees
                            </h1>
                        </div>
                        {dashboard?.invitations && (
                            <Button
                                asChild
                                size="lg"
                                className="rounded-lg text-[13px] font-semibold"
                            >
                                <Link href={invitations(currentTeam!.slug)}>
                                    {canInvite ? (
                                        <>
                                            <UserRoundPlus />
                                            <span>
                                                Invite
                                                <span className="hidden @xl/directory:inline">
                                                    {' '}
                                                    employee
                                                </span>
                                            </span>
                                        </>
                                    ) : (
                                        <>
                                            <Mail /> Invitations
                                        </>
                                    )}
                                </Link>
                            </Button>
                        )}
                    </header>
                    {error && (
                        <p
                            role="alert"
                            className="mb-3 text-destructive-foreground"
                        >
                            {error}
                        </p>
                    )}
                    <div
                        role="group"
                        aria-label="Employment status"
                        className="flex justify-between gap-1 border-b border-border/60 @xl/directory:justify-start @xl/directory:gap-6"
                    >
                        {statuses.map((value) => (
                            <button
                                key={value}
                                aria-pressed={status === value}
                                onClick={() => setStatus(value)}
                                className="group -mb-px flex h-11 cursor-pointer items-center gap-1 border-b-2 border-transparent text-xs font-semibold text-muted-foreground capitalize hover:text-foreground aria-pressed:border-primary aria-pressed:text-primary @xl/directory:text-[13px]"
                            >
                                {value.charAt(0).toUpperCase() + value.slice(1)}
                                <span className="rounded-md bg-muted/60 px-1 text-[11px]/4.5 group-aria-pressed:bg-primary/10 @max-[23rem]/directory:group-aria-[pressed=false]:hidden">
                                    {value === 'all'
                                        ? matches.length
                                        : matches.filter(
                                              (e) => e.status === value,
                                          ).length}
                                </span>
                            </button>
                        ))}
                    </div>
                    <div className="mt-3.5 mb-4 flex flex-wrap items-center gap-2">
                        <div className="relative min-w-0 flex-1 @xl/directory:max-w-sm">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                ref={search}
                                type="search"
                                aria-label="Search employees"
                                placeholder={
                                    isMobile ? 'Search' : 'Search employees'
                                }
                                autoComplete="off"
                                value={query}
                                onChange={(event) =>
                                    setQuery(event.target.value)
                                }
                                className="h-11 rounded-lg border-border/80 bg-card pl-9 shadow-none @xl/directory:h-9"
                            />
                        </div>
                        <Select value={roleId} onValueChange={setRoleId}>
                            <SelectTrigger
                                aria-label="Assigned role"
                                className={cn(
                                    'min-w-0 rounded-lg border-border/80 bg-card font-medium shadow-none data-[size=default]:h-11 @xl/directory:max-w-60 @xl/directory:data-[size=default]:h-9',
                                    roleId === 'all'
                                        ? '@max-xl/directory:size-11 @max-xl/directory:justify-center @max-xl/directory:[&>span]:hidden @max-xl/directory:[&>svg:last-child]:hidden'
                                        : '@max-xl/directory:order-last @max-xl/directory:w-full',
                                )}
                            >
                                <ShieldCheck />
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent
                                avoidCollisions
                                collisionPadding={12}
                                className="max-w-[calc(100vw-1.5rem)]"
                            >
                                <SelectItem value="all">All roles</SelectItem>
                                {Array.from(roles, ([id, name]) => (
                                    <SelectItem
                                        key={id}
                                        value={String(id)}
                                        className="wrap-anywhere whitespace-normal"
                                    >
                                        {name} #{id}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Button
                            size="icon"
                            variant="outline"
                            className="ml-auto size-11 rounded-lg border-border/80 bg-card text-muted-foreground shadow-none @xl/directory:size-9"
                            aria-label={
                                order === 'asc'
                                    ? 'Sort by name, Z to A'
                                    : 'Sort by name, A to Z'
                            }
                            onClick={sort}
                        >
                            <SortIcon />
                        </Button>
                    </div>
                    <div className="overflow-clip rounded-xl border border-border/60 bg-card">
                        <div
                            className={cn(
                                columns,
                                'hidden min-h-10 border-b border-border/60 bg-muted/40 text-xs font-semibold text-muted-foreground @xl/directory:grid',
                            )}
                        >
                            <button
                                className="flex w-fit cursor-pointer items-center gap-1 hover:text-foreground"
                                onClick={sort}
                            >
                                Employee <ArrowUpDown className="size-3.5" />
                            </button>
                            <span>Status</span>
                            <span>Roles</span>
                            <span className={scopeColumn}>Scope</span>
                        </div>
                        <ul className="divide-y divide-border/60">
                            {results.map((employee) => {
                                const id = employee.membership_id;
                                const owner = ownerMembership === id;
                                const past =
                                    employee.role_state === 'historical';
                                const roleNames = employee.roles
                                    .map((role) => role.name)
                                    .join(', ');
                                const summary = roleNames
                                    ? `${past ? 'Past: ' : ''}${roleNames}`
                                    : owner
                                      ? 'Owner'
                                      : past
                                        ? 'No previous roles'
                                        : 'No assigned roles';
                                return (
                                    <li key={id}>
                                        <button
                                            id={`employee-${id}`}
                                            className={cn(
                                                columns,
                                                'group min-h-17 w-full cursor-pointer py-2 text-left hover:bg-muted/30 focus-visible:outline-2 focus-visible:-outline-offset-2 aria-expanded:bg-primary/10 aria-expanded:shadow-[inset_3px_0_var(--primary)] @xl/directory:min-h-16',
                                            )}
                                            aria-label={`${employee.name}, employee #${id}`}
                                            aria-description={`${employee.status}, ${summary}`}
                                            aria-expanded={
                                                open && selection === id
                                            }
                                            onClick={() => {
                                                setClosing(false);
                                                setSelection(id);
                                            }}
                                        >
                                            <EmployeeIdentity
                                                employee={employee}
                                                owner={owner}
                                            >
                                                <span className="hidden text-xs text-muted-foreground @xl/directory:inline">
                                                    #{id}
                                                </span>
                                                <span className="text-xs text-muted-foreground @xl/directory:hidden">
                                                    {summary}
                                                </span>
                                            </EmployeeIdentity>
                                            <EmploymentStatus
                                                status={employee.status}
                                            />
                                            <EmployeeRoles
                                                employee={employee}
                                                owner={owner}
                                                closed={closed}
                                            />
                                            <ChevronRight className="size-4 justify-self-end text-muted-foreground group-aria-expanded:text-primary" />
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                        {!results.length && (
                            <div
                                role="status"
                                className="p-8 text-center text-muted-foreground"
                            >
                                {employees.length ? (
                                    <>
                                        No matching employees.{' '}
                                        <Button
                                            variant="link"
                                            onClick={() => {
                                                setQuery('');
                                                setStatus('all');
                                                setRoleId('all');
                                                search.current?.focus();
                                            }}
                                        >
                                            Clear filters
                                        </Button>
                                    </>
                                ) : (
                                    'No employees yet.'
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </section>
            {overlay ? (
                <Sheet open={open} onOpenChange={(value) => setClosing(!value)}>
                    <SheetContent
                        ref={panel}
                        className="h-dvh bg-card data-[state=closed]:duration-200 data-[state=open]:duration-200 motion-reduce:animate-none! sm:max-w-[clamp(23rem,42vw,28rem)]"
                        overlayClassName="bg-black/25 motion-reduce:animate-none!"
                        showCloseButton={false}
                        onOpenAutoFocus={(event) => {
                            event.preventDefault();
                            profile.current?.focus();
                        }}
                        onCloseAutoFocus={(event) => event.preventDefault()}
                    >
                        {details}
                    </SheetContent>
                </Sheet>
            ) : (
                <div
                    ref={panel}
                    inert={!open}
                    className={cn(
                        'w-full shrink-0 [--profile-width:clamp(22rem,36.5%,30rem)] md:w-(--profile-width) md:border-l md:motion-safe:transition-[margin-right] md:motion-safe:duration-200 md:motion-safe:ease-out',
                        open
                            ? 'md:shadow-[-6px_0_17px_-14px_#57382140]'
                            : 'max-md:hidden md:-mr-(--profile-width)',
                    )}
                >
                    {details}
                </div>
            )}
        </div>
    );
}
