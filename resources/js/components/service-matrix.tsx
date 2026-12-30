import { ChevronLeft, ChevronRight } from 'lucide-react';
import {
    useLayoutEffect,
    useRef,
    useState,
    type KeyboardEvent,
    type ReactNode,
} from 'react';
import {
    executionLabel,
    PermissionList,
    permissions,
    servicePermissions as capabilities,
    serviceRoleGrants,
    scopeLabel,
    type Role,
} from '@/components/role-details';
import { Button } from '@/components/ui/button';
import {
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type Capability = (typeof capabilities)[number];
type Source = number | 'owner';
export type ServiceSources = {
    id: number;
    name: string;
    sources: Record<Capability, Source[]>;
    stations: { name: string; sources: number[] }[];
}[];
type Change = Role & { assigned: boolean };
type Access = {
    viaAnyHistory: Source[];
    before: Source[];
    after: Source[];
    beforeLevel?: string;
    afterLevel?: string;
    needsBefore?: string;
    needsAfter?: string;
    effect?: 'gains' | 'loses' | 'keeps' | 'still lacks';
};
type Cell = Access & {
    id: number;
    name: string;
    permission: Capability;
};

function grantLabel(
    sources: Source[],
    viaAnyHistory: Source[],
    needs?: string,
) {
    if (!sources.length) return 'No access';
    if (needs) return `Needs ${needs}`;
    return sources.every((id) => viaAnyHistory.includes(id))
        ? `Via “${permissions['bills:view-any-history']}”`
        : 'Has access';
}

function result({
    effect,
    after,
    viaAnyHistory,
    needsAfter,
    beforeLevel,
    afterLevel,
}: Access) {
    if (afterLevel)
        return beforeLevel === afterLevel
            ? afterLevel
            : `${beforeLevel} → ${afterLevel}`;
    if (effect === 'gains') return 'Gains access';
    if (effect === 'loses') return 'Loses access';
    if (effect === 'keeps') return 'Keeps access';
    if (!after.length) return 'No access';
    if (after.every((id) => viaAnyHistory.includes(id)))
        return 'No direct grant';
    return needsAfter ? 'Grant only' : 'Has access';
}

function roleName(role: Role) {
    return `${role.name} #${role.id}`;
}

function sourceName(id: Source, roles: Map<number, Role>) {
    return id === 'owner' ? 'Protected owner grant' : roleName(roles.get(id)!);
}

function guestLevel(id: Source, roles: Map<number, Role>) {
    return id === 'owner'
        ? 'Allowed'
        : executionLabel(roles.get(id)!.grants['bills:update-guests']);
}

function tone(cell: Cell) {
    if (!cell.effect || cell.effect === 'still lacks')
        return 'text-muted-foreground';
    return cell.effect === 'loses' ||
        (cell.beforeLevel === 'Allowed' &&
            cell.afterLevel === 'Requires approval')
        ? 'bg-orange-600/10 text-orange-900 dark:text-orange-300'
        : 'bg-emerald-500/10 text-emerald-800 dark:text-emerald-300';
}

function EntryWarning({ branches }: { branches: ServiceSources }) {
    const gaps = branches.filter(
        ({ sources }) =>
            sources['floor:view'].length && !sources['service:access'].length,
    );
    if (!gaps.length) return null;
    return (
        <p className="rounded-lg bg-amber-500/10 p-2 wrap-anywhere">
            View floor without Service entry at{' '}
            {gaps.map((branch) => branch.name).join(', ')}.
        </p>
    );
}

export function ServiceSummary({
    branches,
    closed,
    children,
}: {
    branches: ServiceSources;
    closed: ReadonlySet<number>;
    children: ReactNode;
}) {
    return (
        <section
            aria-label="Service access"
            className="space-y-2 rounded-xl border p-3.5 text-[13px]"
        >
            <div className="flex flex-wrap items-center justify-between gap-x-2">
                <h3 className="text-base font-semibold">Service access</h3>
                {children}
            </div>
            {capabilities.map((permission) => (
                <div
                    className="flex flex-wrap justify-between gap-x-2"
                    key={permission}
                >
                    <span>{permissions[permission]}</span>
                    <span className="text-muted-foreground">
                        {
                            branches.filter(
                                (branch) => branch.sources[permission].length,
                            ).length
                        }{' '}
                        of {branches.length}{' '}
                        {branches.length === 1 ? 'branch' : 'branches'}
                    </span>
                </div>
            ))}
            <div className="flex justify-between">
                <span>View tickets</span>
                <span className="text-muted-foreground">
                    {
                        branches
                            .flatMap((branch) => branch.stations)
                            .filter((station) => station.sources.length).length
                    }{' '}
                    stations
                </span>
            </div>
            {closed.size > 0 && (
                <p className="text-xs text-muted-foreground">
                    Counts exclude closed branches.
                </p>
            )}
            <EntryWarning branches={branches} />
        </section>
    );
}

function CellDetail({
    cell,
    roles,
    closed,
    change,
    children,
}: {
    cell: Cell;
    roles: Map<number, Role>;
    closed: ReadonlySet<number>;
    change?: Change;
    children: ReactNode;
}) {
    const { before, after, permission, viaAnyHistory } = cell;
    const configurable = serviceRoleGrants.some(
        (grant) => grant === permission,
    );
    const ids = new Set([...before, ...after]);
    const indirect = change ? [] : viaAnyHistory;
    const listed = [...ids].filter((id) => !indirect.includes(id));
    const excluded = [...roles.values()].filter((role) => !ids.has(role.id));
    const remaining = listed.filter((id) => id !== change?.id);
    const names = remaining.map((id) => sourceName(id, roles)).join(', ');
    const retained =
        cell.needsBefore || cell.needsAfter
            ? 'Grant retained'
            : 'Still grants access';
    const action = {
        'service:access': 'enter Service',
        'floor:view': 'view the floor',
        'bills:view': 'view bill details',
        'bills:open': 'open a bill',
        'bills:update-guests': 'update guest counts',
        'bills:approve-guest-updates':
            'approve other employees’ guest count changes',
        'orders:take': 'take orders',
        'bills:view-own-history': 'view history for their assigned tables',
        'bills:view-any-history': 'view history for any table',
        'bills:request-payment': 'record a guest’s bill request',
        'bills:resume-ordering': 'resume ordering',
        'bills:cancel-own-empty': 'cancel their own empty bills',
        'bills:cancel-any-empty': 'cancel any empty bill',
    }[permission];
    function explanation() {
        if (permission === 'bills:cancel-any-empty')
            return after.length
                ? 'Protected owner grant · All current and future branches. Includes tables assigned to other waiters.'
                : 'Only the active owner can cancel another waiter’s empty bill. Roles cannot grant access.';
        if (!configurable)
            return after.length
                ? 'Protected owner grant · All current and future branches. Applies only to tables assigned to the owner.'
                : 'Only the active owner can do this on their assigned tables. Roles cannot grant access.';
        if (!ids.size) return 'No assigned role grants this permission here.';
        if (cell.afterLevel && after.length)
            return `Access comes from ${after.map((id) => sourceName(id, roles)).join(', ')}. Direct access takes precedence over approval.`;
        if (!cell.effect && viaAnyHistory.length === after.length)
            return `“${permissions['bills:view-any-history']}” includes assigned tables.`;
        if (cell.needsAfter)
            return `The history grant comes from ${after.map((id) => sourceName(id, roles)).join(', ')}.`;
        if (!change || !cell.effect) return `Access comes from ${names}.`;
        if (cell.needsBefore && after.length)
            return `${roleName(change)} provides the ${cell.needsBefore} needed to ${action}.`;
        if (!remaining.length && viaAnyHistory.includes(change.id))
            return change.assigned
                ? `Removing ${roleName(change)} ends coverage for assigned tables through “${permissions['bills:view-any-history']}”.`
                : `${roleName(change)} will cover assigned tables through “${permissions['bills:view-any-history']}”.`;
        if (!after.length)
            return `${roleName(change)} is the only role that grants this permission here.`;
        if (!before.length)
            return `With ${roleName(change)}, the employee will have permission to ${action}.`;
        return change.assigned
            ? `Access continues through ${names} after you remove ${roleName(change)}.`
            : `Access already comes from ${names}. ${roleName(change)} will also grant it.`;
    }
    function grantScope(id: Source) {
        if (id === 'owner') return 'All current and future branches';
        const grants = roles.get(id)!.grants;
        if (viaAnyHistory.includes(id))
            return `${permissions['bills:view-any-history']} · ${scopeLabel(grants['bills:view-any-history'], closed)}`;
        return scopeLabel(grants[permission], closed);
    }
    return (
        <div className="rounded-xl border bg-card px-3 pt-3">
            <div aria-live="polite" aria-atomic="true">
                <div className="flex flex-wrap items-center justify-between gap-1">
                    <h4 className="text-sm font-semibold">
                        {cell.name} · {permissions[permission]}
                    </h4>
                    <span
                        className={cn(
                            'rounded-md px-2 py-1 text-xs font-semibold',
                            tone(cell),
                        )}
                    >
                        {result(cell)}
                    </span>
                </div>
                <p className="mt-1">{explanation()}</p>
                {cell.needsAfter && (
                    <p>Viewing history also requires {cell.needsAfter}.</p>
                )}
            </div>
            <div
                className={cn(
                    'relative',
                    configurable || children ? 'min-h-11' : 'pb-3',
                )}
            >
                <details
                    hidden={!configurable}
                    key={`${cell.id}:${permission}`}
                >
                    <summary className="w-fit cursor-pointer py-3 font-medium text-primary">
                        Role details
                    </summary>
                    {change && (
                        <div className="flex justify-between gap-4 border-t py-2 text-xs">
                            <div>
                                Now
                                <strong className="block">
                                    {cell.beforeLevel ??
                                        grantLabel(
                                            before,
                                            viaAnyHistory,
                                            cell.needsBefore,
                                        )}
                                </strong>
                            </div>
                            <div>
                                After{' '}
                                {change.assigned ? 'removing' : 'assigning'}{' '}
                                {roleName(change)}
                                <strong className="block">
                                    {cell.afterLevel ??
                                        grantLabel(
                                            after,
                                            viaAnyHistory,
                                            cell.needsAfter,
                                        )}
                                </strong>
                            </div>
                        </div>
                    )}
                    <ul>
                        {listed.map((id) => (
                            <li
                                key={id}
                                className="flex items-center justify-between gap-3 border-t py-2"
                            >
                                <div className="font-medium">
                                    {sourceName(id, roles)}
                                    <span className="block text-xs font-normal text-muted-foreground">
                                        {cell.afterLevel &&
                                            `${guestLevel(id, roles)} · `}
                                        {grantScope(id)}
                                    </span>
                                </div>
                                {change && (
                                    <span className="max-w-1/2 text-right text-xs font-medium">
                                        {!after.includes(id)
                                            ? 'Role removed'
                                            : !before.includes(id)
                                              ? 'Role added'
                                              : retained}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                    {indirect.map((id) => (
                        <p className="border-t py-2 text-xs" key={id}>
                            <b>{sourceName(id, roles)}</b> · Covers assigned
                            tables here through “
                            {permissions['bills:view-any-history']}”.
                        </p>
                    ))}
                    {excluded.length > 0 && (
                        <details className="border-t">
                            <summary className="cursor-pointer py-3 font-medium text-primary">
                                Why other roles don’t apply ({excluded.length})
                            </summary>
                            {excluded.map((role) => (
                                <p className="pb-2 text-xs" key={role.id}>
                                    <b>{roleName(role)}</b> ·{' '}
                                    {role.grants[permission]
                                        ? `Only covers ${scopeLabel(role.grants[permission], closed)}.`
                                        : `Does not grant permission to ${action}.`}
                                </p>
                            ))}
                        </details>
                    )}
                    {!roles.size && !ids.size && (
                        <p className="pb-3">No roles assigned.</p>
                    )}
                </details>
                {children}
            </div>
        </div>
    );
}

type MatrixProps = {
    branches: ServiceSources;
    roles: Role[];
    closed: ReadonlySet<number>;
    change?: Change;
    employee: { name: string; membership_id: number };
    warning?: ReactNode;
};

export default function ServiceMatrix({
    children,
    ...props
}: MatrixProps & { children: ReactNode }) {
    const { change, employee } = props;
    const title = useRef<HTMLHeadingElement>(null);
    return (
        <DialogContent
            className="flex h-dvh max-w-full scroll-pb-18 flex-col gap-0 overflow-y-auto overscroll-contain rounded-none border-0 bg-card p-0 sm:h-auto sm:max-h-[90dvh] sm:max-w-3xl sm:rounded-2xl"
            overlayClassName="bg-black/45"
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                title.current?.focus();
            }}
        >
            <header className="border-b py-4 pr-12 pl-4 wrap-anywhere sm:pl-6">
                <DialogTitle ref={title} tabIndex={-1} className="outline-none">
                    {change
                        ? `${change.assigned ? 'Remove' : 'Assign'} ${roleName(change)}?`
                        : 'Service permissions'}
                </DialogTitle>
                <DialogDescription className="mt-1">
                    {employee.name} · Employee #{employee.membership_id}
                </DialogDescription>
            </header>
            <MatrixBody {...props} />
            <footer className="sticky bottom-0 z-20 mt-auto flex shrink-0 flex-wrap items-center justify-end gap-2 border-t bg-card p-3 sm:px-6 [&_button]:min-h-11">
                {children}
            </footer>
        </DialogContent>
    );
}

function impact(changed: Cell[], total: number, employee: string) {
    if (!changed.length) return <p>Service permissions stay the same.</p>;
    const groups = Map.groupBy(
        changed,
        (cell) =>
            `${cell.permission}:${cell.afterLevel ? result(cell) : cell.effect}`,
    );
    return Array.from(groups, ([key, cells]) => {
        const [cell] = cells;
        const access = {
            'service:access': 'Service entry',
            'floor:view': 'floor access',
            'bills:view': 'access to bill details',
            'bills:open': 'permission to open bills',
            'bills:update-guests': 'permission to update guest counts',
            'bills:approve-guest-updates':
                'permission to approve guest count changes for others',
            'orders:take': 'permission to take orders',
            'bills:view-own-history':
                'access to history for their assigned tables',
            'bills:view-any-history': 'access to history for any table',
            'bills:request-payment':
                'permission to record a guest’s bill request',
            'bills:resume-ordering': 'permission to resume ordering',
            'bills:cancel-own-empty':
                'permission to cancel their own empty bills',
            'bills:cancel-any-empty': 'permission to cancel any empty bill',
        }[cell.permission];
        const locations =
            cells.length === total
                ? 'all branches'
                : cells.length > 2
                  ? `${cells.length} branches`
                  : cells.map((item) => item.name).join(', ');
        if (cell.afterLevel)
            return (
                <p key={key}>
                    {employee} · Update guest count at {locations}:{' '}
                    {result(cell)}.
                </p>
            );
        return (
            <p
                key={key}
                className={cn(cell.effect !== 'keeps' && 'font-semibold')}
            >{`${employee} ${cell.effect} ${access} at ${locations}.`}</p>
        );
    });
}

function cellNote(cell: Cell, roles: Map<number, Role>, change?: Change) {
    if (cell.needsAfter) return `Needs ${cell.needsAfter}`;
    if (!change) return '';
    if (!cell.effect) return 'Unchanged';
    if (!cell.after.length) return `Only ${roleName(change)}`;
    const source =
        cell.after.find(
            (id) =>
                id !== change.id &&
                (!cell.afterLevel || guestLevel(id, roles) === cell.afterLevel),
        ) ?? change.id;
    return `Via ${sourceName(source, roles)}`;
}

function MatrixBody({
    branches,
    roles,
    closed,
    change,
    employee,
    warning,
}: MatrixProps) {
    const [selection, select] = useState<{
        id: number;
        permission: Capability;
    }>();
    const [filtered, filter] = useState(false);
    const known = new Map(roles.map((role) => [role.id, role]));
    if (change) known.set(change.id, change);
    function isKnown(source: Source) {
        return source === 'owner' || known.has(source);
    }
    function access(
        sources: Source[],
        anyHistory: Source[] = [],
        missing?: { before: string; after: string },
    ): Access {
        const grants = sources.filter(isKnown);
        const viaAnyHistory = anyHistory.filter(
            (source) => isKnown(source) && !grants.includes(source),
        );
        // A broader grant covers assigned tables on whichever side includes its role.
        grants.push(...viaAnyHistory);
        const unchanged = grants.filter((source) => source !== change?.id);
        const before = change?.assigned ? grants : unchanged;
        const after = change?.assigned ? unchanged : grants;
        const needsBefore = before.length ? missing?.before : undefined;
        const needsAfter = after.length ? missing?.after : undefined;
        const hadAccess = before.length > 0 && !needsBefore;
        const hasAccess = after.length > 0 && !needsAfter;
        let effect: Access['effect'];
        if (hadAccess !== hasAccess) effect = hasAccess ? 'gains' : 'loses';
        else if (before.length !== after.length)
            effect = hasAccess ? 'keeps' : 'still lacks';
        return {
            viaAnyHistory,
            before,
            after,
            needsBefore,
            needsAfter,
            effect,
        };
    }
    const stations = branches.flatMap((branch) =>
        branch.stations.map((station) => ({
            label: `${branch.name} · ${station.name}`,
            ...access(station.sources),
            entry: access(branch.sources['service:access']).after.length,
        })),
    );
    const columns = branches.map(({ id, name, sources }) => {
        const entry = access(sources['service:access']);
        const floor = access(sources['floor:view']);
        function missing(side: 'before' | 'after') {
            return [
                !entry[side].length && 'Service entry',
                !floor[side].length && 'floor access',
            ]
                .filter(Boolean)
                .join(' and ');
        }
        const needs = { before: missing('before'), after: missing('after') };
        return capabilities.map((permission) => {
            const own = permission === 'bills:view-own-history';
            const history = own || permission === 'bills:view-any-history';
            const cell: Cell = {
                id,
                name,
                permission,
                ...access(
                    sources[permission],
                    own ? sources['bills:view-any-history'] : [],
                    history ? needs : undefined,
                ),
            };
            if (permission === 'bills:update-guests') {
                const level = (ids: Source[]) =>
                    !ids.length
                        ? 'Denied'
                        : ids.some(
                                (source) =>
                                    guestLevel(source, known) === 'Allowed',
                            )
                          ? 'Allowed'
                          : 'Requires approval';
                cell.beforeLevel = level(cell.before);
                cell.afterLevel = level(cell.after);
            }
            return cell;
        });
    });
    const missingEntry = columns.filter(
        (column) =>
            !column.some(
                (cell) =>
                    cell.permission === 'service:access' && cell.after.length,
            ) &&
            column.some(
                (cell) =>
                    (cell.permission === 'bills:update-guests' ||
                        cell.permission === 'bills:approve-guest-updates') &&
                    cell.after.length,
            ),
    );
    const changed = columns.flat().filter((cell) => cell.effect);
    const affected = new Set(changed.map((cell) => cell.id));
    const visible = filtered
        ? columns.filter(([cell]) => affected.has(cell.id))
        : columns;
    const selected =
        visible
            .flat()
            .find(
                (cell) =>
                    cell.id === selection?.id &&
                    cell.permission === selection.permission,
            ) ??
        changed[0] ??
        visible[0]?.[0];
    const priority =
        changed.find(
            (cell) => cell.effect === 'gains' || cell.effect === 'loses',
        ) ?? changed[0];
    const scroller = useRef<HTMLDivElement>(null);
    const [first, setFirst] = useState(0);
    const [width, setWidth] = useState(0);
    const pin = width >= 480 ? 120 : 84;
    const count = Math.min(
        visible.length,
        Math.max(2, Math.floor((width - pin) / 104)),
    );
    const overflow = visible.length > count;
    const step = (width - pin - (overflow ? 16 : 0)) / (count || 1);
    const index = visible.findIndex(([cell]) => cell.id === selected?.id);
    useLayoutEffect(() => {
        const box = scroller.current;
        if (!box) return;
        const observer = new ResizeObserver(() => setWidth(box.clientWidth));
        observer.observe(box);
        return () => observer.disconnect();
    }, []);
    function move(to: number) {
        scroller.current?.scrollTo({ left: to * step, behavior: 'instant' });
    }
    function focusCell(cell: Cell) {
        const button = scroller.current?.querySelector<HTMLButtonElement>(
            `[data-cell="${cell.id}:${cell.permission}"]`,
        );
        button?.focus({ preventScroll: true });
        button?.scrollIntoView({
            block: 'nearest',
            inline: 'nearest',
            behavior: 'instant',
        });
    }
    function navigateRow(
        event: KeyboardEvent<HTMLButtonElement>,
        row: number,
        position: number,
    ) {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        event.preventDefault();
        const next = visible[position + (event.key === 'ArrowLeft' ? -1 : 1)];
        if (next) focusCell(next[row]);
    }
    useLayoutEffect(() => {
        const box = scroller.current;
        if (!box || !width) return;
        const start = Math.round(box.scrollLeft / step);
        if (index < start || index >= start + count)
            box.scrollTo({ left: index * step, behavior: 'instant' });
        setFirst(Math.round(box.scrollLeft / step));
    }, [index, count, step, width, filtered]);
    const last = first + count - 1;
    const drag = useRef<{ x: number; left: number } | null>(null);
    return (
        <section
            aria-label="Service access"
            className="shrink-0 space-y-2 p-3 text-[13px] wrap-anywhere sm:space-y-3 sm:p-6"
        >
            {change && (
                <div
                    className={cn(
                        'flex items-center justify-between gap-2 rounded-xl bg-muted p-3',
                        priority && tone(priority),
                    )}
                >
                    <div>
                        {!changed.length && change.grants['tickets:view']
                            ? 'Branch-wide permissions stay the same.'
                            : impact(changed, branches.length, employee.name)}
                    </div>
                    {priority && (
                        <Button
                            variant="outline"
                            className="h-auto min-h-11 max-w-2/5 shrink-0 px-2 text-xs whitespace-normal"
                            onClick={() => {
                                select(priority);
                                focusCell(priority);
                            }}
                        >
                            See {priority.name}
                        </Button>
                    )}
                </div>
            )}
            {change ? warning : <EntryWarning branches={branches} />}
            {missingEntry.length > 0 && (
                <p className="rounded-lg bg-amber-500/10 p-2 wrap-anywhere">
                    Guest count permissions without Service entry at{' '}
                    {missingEntry.map(([cell]) => cell.name).join(', ')}.
                </p>
            )}
            {stations.length > 0 && (
                <details
                    open={!!change?.grants['tickets:view']}
                    className="rounded-xl border px-3"
                >
                    <summary className="cursor-pointer py-3 font-semibold">
                        View tickets by station
                    </summary>
                    {stations.map((station, index) => (
                        <div
                            key={index}
                            className="grid gap-1 border-t py-2 sm:grid-cols-2"
                        >
                            <span>{station.label}</span>
                            <div>
                                <strong>{result(station)}</strong>
                                {station.after.length > 0 &&
                                    !station.entry &&
                                    ' · No Service entry'}
                                {Array.from(
                                    new Set([
                                        ...station.before,
                                        ...station.after,
                                    ]),
                                ).map((id) => (
                                    <p
                                        key={id}
                                        className="text-muted-foreground"
                                    >
                                        {sourceName(id, known)}
                                        {id === change?.id &&
                                            (change.assigned
                                                ? ' (removed)'
                                                : ' (added)')}
                                    </p>
                                ))}
                            </div>
                        </div>
                    ))}
                </details>
            )}
            {change &&
                !change.grants['tickets:view'] &&
                !capabilities.some(
                    (permission) => change.grants[permission],
                ) && <PermissionList role={change} closed={closed} />}
            <div className="flex flex-wrap items-center justify-between gap-1">
                <h3 className="text-sm font-semibold">Access by branch</h3>
                {affected.size > 0 && affected.size < branches.length && (
                    <label className="flex min-h-11 cursor-pointer items-center gap-2 text-xs">
                        <input
                            type="checkbox"
                            className="size-4 accent-primary"
                            checked={filtered}
                            onChange={(e) => filter(e.target.checked)}
                        />
                        Affected only ({affected.size})
                    </label>
                )}
            </div>
            <div
                ref={scroller}
                className="snap-x snap-mandatory [scrollbar-width:none] overflow-x-auto overscroll-x-contain rounded-xl border motion-safe:scroll-smooth"
                style={{ scrollPaddingLeft: pin }}
                onScroll={(e) =>
                    setFirst(
                        Math.max(
                            0,
                            Math.min(
                                visible.length - count,
                                Math.round(e.currentTarget.scrollLeft / step),
                            ),
                        ),
                    )
                }
                onPointerDown={(e) => {
                    if (overflow && e.pointerType === 'mouse' && e.button === 0)
                        drag.current = {
                            x: e.clientX,
                            left: e.currentTarget.scrollLeft,
                        };
                }}
                onPointerMove={(e) => {
                    const box = e.currentTarget;
                    if (!drag.current || !e.buttons) return;
                    const delta = drag.current.x - e.clientX;
                    if (Math.abs(delta) > 5) {
                        box.setPointerCapture(e.pointerId);
                        box.style.scrollSnapType = 'none';
                        box.scrollTo({
                            left: drag.current.left + delta,
                            behavior: 'instant',
                        });
                    }
                }}
                onPointerUp={() => {
                    drag.current = null;
                }}
                onLostPointerCapture={(e) => {
                    drag.current = null;
                    e.currentTarget.style.scrollSnapType = '';
                }}
            >
                <table
                    aria-label="Service grants"
                    className="table-fixed text-center text-xs select-none"
                    style={{
                        width: width ? pin + step * visible.length : '100%',
                    }}
                >
                    <thead className="bg-muted">
                        <tr>
                            <th
                                scope="col"
                                style={{ width: pin }}
                                className="sticky left-0 z-10 bg-muted py-2 pr-1 pl-2 text-left tracking-tight"
                            >
                                Permission
                            </th>
                            {visible.map(([cell]) => (
                                <th
                                    key={cell.id}
                                    scope="col"
                                    className="snap-start border-l p-2.5"
                                >
                                    {cell.name}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {capabilities.map((permission, i) => (
                            <tr key={permission} className="border-t">
                                <th
                                    scope="row"
                                    className="sticky left-0 z-10 bg-card p-2 text-left font-medium shadow-sm"
                                >
                                    {permissions[permission]}
                                </th>
                                {visible.map((column, position) => {
                                    const cell = column[i];
                                    const note = cellNote(cell, known, change);
                                    return (
                                        <td
                                            key={cell.id}
                                            className="border-l p-1"
                                        >
                                            <button
                                                type="button"
                                                data-cell={`${cell.id}:${permission}`}
                                                aria-label={`${cell.name}, ${permissions[permission]}: ${result(cell)}`}
                                                aria-pressed={selected === cell}
                                                onKeyDown={(event) =>
                                                    navigateRow(
                                                        event,
                                                        i,
                                                        position,
                                                    )
                                                }
                                                onClick={() => select(cell)}
                                                className={cn(
                                                    'min-h-14 w-full cursor-pointer scroll-my-2 rounded-lg px-1 py-2 font-semibold hover:ring-1 hover:ring-border aria-pressed:ring-2 aria-pressed:ring-primary',
                                                    tone(cell),
                                                )}
                                            >
                                                {result(cell)}
                                                {note && (
                                                    <span className="mt-1 block text-[11px] font-normal">
                                                        {note}
                                                    </span>
                                                )}
                                            </button>
                                        </td>
                                    );
                                })}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {overflow && (
                <div className="grid grid-cols-[1fr_auto_1fr] items-center gap-2 text-xs">
                    <Button
                        variant="link"
                        aria-label="Previous branch"
                        className="h-11 justify-start truncate px-0! text-xs disabled:invisible"
                        disabled={first <= 0}
                        onClick={() => move(first - 1)}
                    >
                        <ChevronLeft />
                        <span className="truncate">
                            {visible[first - 1]?.[0].name}
                        </span>
                    </Button>
                    <span
                        aria-live="polite"
                        className="text-center text-muted-foreground tabular-nums"
                    >
                        {first + 1}–{last + 1} of {visible.length} branches
                        <span className="mt-1 block h-1 overflow-hidden rounded bg-muted">
                            <span
                                className="block h-full rounded bg-primary"
                                style={{
                                    width: `${(100 * count) / visible.length}%`,
                                    marginLeft: `${(100 * first) / visible.length}%`,
                                }}
                            />
                        </span>
                    </span>
                    <Button
                        variant="link"
                        aria-label="Next branch"
                        className="h-11 justify-end truncate px-0! text-xs disabled:invisible"
                        disabled={last >= visible.length - 1}
                        onClick={() => move(first + 1)}
                    >
                        <span className="truncate">
                            {visible[last + 1]?.[0].name}
                        </span>
                        <ChevronRight />
                    </Button>
                </div>
            )}
            {selected ? (
                <CellDetail
                    cell={selected}
                    roles={known}
                    closed={closed}
                    change={change}
                >
                    {(index < first || index > last) && (
                        <Button
                            variant="link"
                            className="absolute top-0 right-0 h-11 text-xs"
                            onClick={() => focusCell(selected)}
                        >
                            Show cell
                        </Button>
                    )}
                </CellDetail>
            ) : (
                <p>No branches to display.</p>
            )}
            <p className="text-xs text-muted-foreground">
                Permissions alone do not guarantee a live session.
            </p>
        </section>
    );
}
