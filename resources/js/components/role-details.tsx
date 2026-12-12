const permissions = {
    'dashboard:access': 'Access Dashboard',
    'service:access': 'Access Service',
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
    service_access: 'Service access',
    terminal_administrator: 'Terminal administrator',
    employee_administrator: 'Employee administrator',
};

type Grant = {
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

function scopeLabel({ scope, branches }: Grant, closed?: ReadonlySet<number>) {
    switch (scope) {
        case 'restaurant':
            return 'Restaurant';
        case 'all_branches':
            return 'All branches. Includes current and future branches.';
        case 'named_branches':
            return branches
                .map((branch) =>
                    closed?.has(branch.id)
                        ? `${branch.name} (permanently closed)`
                        : branch.name,
                )
                .join(', ');
    }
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

export function PermissionList({
    role,
    closed,
}: {
    role: Pick<Role, 'grants'> | Template;
    closed?: ReadonlySet<number>;
}) {
    const rows =
        'grants' in role
            ? Object.entries(role.grants).map(([permission, grant]) => ({
                  permission,
                  scope: scopeLabel(grant, closed),
              }))
            : role.permissions.map(({ permission, branch_scoped }) => ({
                  permission,
                  scope: branch_scoped ? 'By branch' : 'Restaurant',
              }));
    return (
        <dl className="mb-3 divide-y rounded-lg bg-muted/50 px-4 text-sm wrap-anywhere">
            {rows.map(({ permission, scope }) => (
                <div
                    key={permission}
                    className="grid gap-1 py-2 sm:grid-cols-2"
                >
                    <dt>
                        {permissions[permission as keyof typeof permissions] ??
                            permission}
                    </dt>
                    <dd className="text-muted-foreground">{scope}</dd>
                </div>
            ))}
        </dl>
    );
}
