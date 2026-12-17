import { useState } from 'react';
import { permissions, scopeLabel, type Role } from '@/components/role-details';
import { cn } from '@/lib/utils';

const capabilities = ['service:access', 'floor:view'] as const;
type Capability = (typeof capabilities)[number];
type Source = number | 'owner';
export type ServiceSources = {
    id: number;
    name: string;
    sources: Record<Capability, Source[]>;
}[];

function result(ids: Source[]) {
    return ids.length ? `Yes (${ids.length})` : 'No';
}

export default function ServiceMatrix({
    branches,
    roles,
    closed,
    change,
}: {
    branches: ServiceSources;
    roles: Role[];
    closed: ReadonlySet<number>;
    change?: Role & { assigned: boolean };
}) {
    const [selection, select] = useState<string>();
    const current = new Map(roles.map((role) => [role.id, role]));
    const proposed = new Map(current);
    if (change?.assigned) proposed.delete(change.id);
    else if (change) proposed.set(change.id, change);

    const rows = capabilities.map((permission) =>
        branches.map(({ id, name, sources }) => {
            const ids = sources[permission];
            return {
                key: `${id}:${permission}`,
                permission,
                name,
                before: ids.filter(
                    (source) => source === 'owner' || current.has(source),
                ),
                after: ids.filter(
                    (source) => source === 'owner' || proposed.has(source),
                ),
            };
        }),
    );
    const cells = rows.flat();
    const selected =
        cells.find((cell) => cell.key === selection) ??
        cells.find((cell) => cell.before.length !== cell.after.length) ??
        cells[0];
    const gaps = rows[1].filter(
        (cell, index) =>
            cell.after.length &&
            !rows[0][index].after.length &&
            !closed.has(branches[index].id),
    );

    function sources(label: string, ids: Source[]) {
        return (
            <div>
                <h5 className="font-medium">{label}</h5>
                {!ids.length && (
                    <p className="text-muted-foreground">No grant</p>
                )}
                <ul className="space-y-1">
                    {ids.map((id) => {
                        const role =
                            id === 'owner'
                                ? null
                                : (current.get(id) ?? proposed.get(id))!;
                        return (
                            <li key={id}>
                                {role
                                    ? `${role.name} #${role.id}`
                                    : 'Protected owner grant'}
                                <span className="block text-muted-foreground">
                                    {role
                                        ? scopeLabel(
                                              role.grants[selected.permission],
                                              closed,
                                          )
                                        : 'All current and future branches'}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            </div>
        );
    }

    return (
        <section
            aria-label="Service access"
            className="space-y-2 border-t pt-4 text-[13px] wrap-anywhere"
        >
            <h3 className="text-sm font-semibold">Service access by branch</h3>
            <p className="text-muted-foreground">
                {change && 'Current → proposed. '}Select a cell to see its grant
                sources. Grants alone do not guarantee a live session.
            </p>
            <div className="overflow-x-auto rounded-lg border">
                <table
                    className="w-full text-center text-xs"
                    aria-label="Service grants"
                >
                    <thead className="bg-muted/60">
                        <tr>
                            <th
                                scope="col"
                                className="sticky left-0 bg-card p-2 text-left"
                            >
                                Permission
                            </th>
                            {branches.map((branch) => (
                                <th
                                    key={branch.id}
                                    scope="col"
                                    className="min-w-20 p-2"
                                >
                                    {branch.name}
                                    {closed.has(branch.id) && ' (closed)'}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, index) => (
                            <tr key={capabilities[index]} className="border-t">
                                <th
                                    scope="row"
                                    className="sticky left-0 w-24 min-w-20 bg-card p-2 text-left font-medium"
                                >
                                    {permissions[capabilities[index]]}
                                </th>
                                {row.map((cell) => {
                                    const text =
                                        result(cell.before) +
                                        (change
                                            ? ` → ${result(cell.after)}`
                                            : '');
                                    return (
                                        <td key={cell.key} className="p-0.5">
                                            <button
                                                type="button"
                                                aria-pressed={
                                                    selected.key === cell.key
                                                }
                                                aria-label={`${cell.name}, ${permissions[cell.permission]}: ${text}`}
                                                onClick={() => select(cell.key)}
                                                className={cn(
                                                    'min-h-11 w-full cursor-pointer rounded-md p-1 font-medium hover:bg-muted aria-pressed:bg-primary/10 aria-pressed:ring-1 aria-pressed:ring-primary',
                                                    cell.after.length
                                                        ? 'text-emerald-800 dark:text-emerald-400'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                <span className="whitespace-nowrap">
                                                    {result(cell.before)}
                                                </span>
                                                {change && (
                                                    <>
                                                        {' '}
                                                        →{' '}
                                                        <span className="whitespace-nowrap">
                                                            {result(cell.after)}
                                                        </span>
                                                    </>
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
            {!change && gaps.length > 0 && (
                <p className="rounded-lg bg-amber-500/10 p-2">
                    View floor without Service entry at{' '}
                    {gaps.map((cell) => cell.name).join(', ')}.
                </p>
            )}
            {selected && (
                <div
                    aria-live="polite"
                    className="space-y-2 rounded-lg bg-muted/40 p-3"
                >
                    <h4 className="font-semibold">
                        {selected.name} · {permissions[selected.permission]}
                    </h4>
                    <div
                        className={cn('grid gap-3', change && 'sm:grid-cols-2')}
                    >
                        {sources(
                            change ? 'Current' : 'Grant sources',
                            selected.before,
                        )}
                        {change && sources('Proposed', selected.after)}
                    </div>
                </div>
            )}
        </section>
    );
}
