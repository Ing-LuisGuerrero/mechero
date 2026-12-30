import { Monitor, UsersRound, Utensils } from 'lucide-react';

export const meseroDefaults = [
    'service:access',
    'floor:view',
    'bills:view',
    'bills:open',
    'bills:update-guests',
    'orders:take',
    'bills:view-own-history',
] as const;

export const serviceRoleGrants = [
    ...meseroDefaults,
    'bills:view-any-history',
    'bills:approve-guest-updates',
] as const;

export const servicePermissions = [
    ...serviceRoleGrants,
    'bills:request-payment',
    'bills:resume-ordering',
    'bills:cancel-own-empty',
    'bills:cancel-any-empty',
] as const;

export const permissions = {
    'dashboard:access': 'Access Dashboard',
    'service:access': 'Access Service',
    'floor:view': 'View floor',
    'bills:view': 'View bill details',
    'bills:open': 'Open bill',
    'bills:update-guests': 'Update guest count',
    'bills:approve-guest-updates': 'Approve others: guest count',
    'orders:take': 'Take orders',
    'bills:view-own-history': 'View own table history',
    'bills:view-any-history': 'View any table history',
    'tickets:view': 'View tickets',
    'bills:request-payment': 'Record bill request',
    'bills:resume-ordering': 'Resume ordering',
    'bills:cancel-own-empty': 'Cancel own empty bills',
    'bills:cancel-any-empty': 'Cancel any empty bill',
    'employees:view': 'View employees',
    'employees:invite': 'Invite employees',
    'roles:view': 'View roles',
    'roles:assign': 'Assign roles',
    'roles:remove': 'Remove roles',
    'invitations:view': 'View invitations',
    'invitations:administer': 'Manage invitations',
    'terminals:view': 'View terminals',
    'terminals:authorize': 'Authorize terminals',
    'terminals:revoke': 'Revoke terminals',
};

export const templateNames = {
    custom_service: 'Custom Service role',
    service_access: 'Service access',
    terminal_administrator: 'Terminal administrator',
    employee_administrator: 'Employee administrator',
};

export const roleIcons = {
    custom_service: Utensils,
    service_access: Utensils,
    terminal_administrator: Monitor,
    employee_administrator: UsersRound,
};

export type Grant = {
    level?: 'requires_approval';
    stations?: Record<string, string>;
    scope: 'restaurant' | 'named_branches' | 'all_branches';
    branches: { id: number; name: string }[];
};

export type Role = {
    id: number;
    name: string;
    template: keyof typeof templateNames;
    grants: Record<string, Grant>;
};

export type Template = {
    template: keyof typeof templateNames;
    permissions: {
        permission: keyof typeof permissions;
        branch_scoped: boolean;
    }[];
};

export function executionLabel(grant?: Grant) {
    if (!grant) return 'Denied';
    return grant.level === 'requires_approval'
        ? 'Requires approval'
        : 'Allowed';
}

function permissionLabel(permission: string, grant?: Grant) {
    if (permission === 'bills:update-guests' && grant)
        return `${permissions[permission]} · ${executionLabel(grant)}`;
    return permissions[permission as keyof typeof permissions] ?? permission;
}

export function scopeLabel(
    { scope, branches, stations }: Grant,
    closed?: ReadonlySet<number>,
) {
    if (stations)
        return branches
            .map(
                ({ id, name }) =>
                    `${name}${closed?.has(id) ? ' (closed)' : ''}: ${Object.entries(
                        stations,
                    )
                        .filter(([key]) => key.startsWith(`${id}:`))
                        .map(([, station]) => station)
                        .join(', ')}`,
            )
            .join('; ');
    switch (scope) {
        case 'restaurant':
            return 'Restaurant';
        case 'all_branches':
            return 'All branches. Includes current and future branches.';
        case 'named_branches':
            return branches
                .map((branch) =>
                    closed?.has(branch.id)
                        ? `${branch.name} (closed)`
                        : branch.name,
                )
                .join(', ');
    }
}

export function roleScopes(role: Role, closed: ReadonlySet<number>) {
    const groups = Map.groupBy(Object.entries(role.grants), ([, grant]) =>
        grant.stations
            ? 'stations'
            : grant.scope === 'named_branches'
              ? grant.branches
                    .map((branch) => branch.id)
                    .sort((a, b) => a - b)
                    .join(',')
              : grant.scope,
    );

    return Array.from(groups, ([key, grants]) => {
        const grant = grants[0][1];
        return {
            key,
            scope: grant.scope,
            label:
                grant.scope === 'all_branches'
                    ? 'All current and future branches'
                    : scopeLabel(grant, closed),
            permissions: grants.map(([permission, grant]) =>
                permissionLabel(permission, grant),
            ),
        };
    });
}

export function RoleDetails({
    role,
    closed,
}: {
    role: Role | Template;
    closed?: ReadonlySet<number>;
}) {
    const template = templateNames[role.template];
    return (
        <details className="group text-sm wrap-anywhere">
            <summary className="cursor-pointer py-3 font-medium hover:underline">
                {'id' in role ? (
                    <>
                        {role.name}{' '}
                        <span className="font-normal text-muted-foreground">
                            #{role.id} · {template}
                        </span>
                    </>
                ) : (
                    template
                )}
            </summary>
            <PermissionList role={role} closed={closed} />
        </details>
    );
}

export function grantRow(
    permission: string,
    grant: Grant,
    closed?: ReadonlySet<number>,
) {
    return {
        permission: permissionLabel(permission, grant),
        scope: scopeLabel(grant, closed),
    };
}

export function PermissionList({
    role,
    closed,
}: {
    role: Pick<Role, 'grants' | 'template'> | Template;
    closed?: ReadonlySet<number>;
}) {
    const rows =
        'grants' in role
            ? Object.entries(role.grants).map(([permission, grant]) =>
                  grantRow(permission, grant, closed),
              )
            : role.permissions.map(({ permission, branch_scoped }) => ({
                  permission: permissionLabel(permission),
                  scope: branch_scoped ? 'By branch' : 'Restaurant',
              }));
    if ('grants' in role && role.template === 'custom_service') {
        for (const key of [
            'bills:update-guests',
            'bills:approve-guest-updates',
        ]) {
            if (!role.grants[key])
                rows.push({
                    permission: permissionLabel(key),
                    scope: 'Denied',
                });
        }
    }
    return <PermissionRows rows={rows} />;
}

export function PermissionRows({
    rows,
}: {
    rows: { permission: string; scope: string }[];
}) {
    return (
        <dl className="mb-3 divide-y rounded-lg bg-muted/50 px-4 text-sm wrap-anywhere">
            {rows.map(({ permission, scope }) => (
                <div
                    key={permission}
                    className="grid gap-1 py-2 sm:grid-cols-2"
                >
                    <dt>{permission}</dt>
                    <dd className="text-muted-foreground">{scope}</dd>
                </div>
            ))}
        </dl>
    );
}
