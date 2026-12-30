import {
    grantRow,
    PermissionList,
    PermissionRows,
    templateNames,
    type Grant,
    type Role,
} from '@/components/role-details';

export default function ReactivationRoles({ roles }: { roles: Role[] }) {
    const grants: Record<
        string,
        { allowed?: Grant; requires_approval?: Grant }
    > = {};
    for (const role of roles) {
        for (const [permission, grant] of Object.entries(role.grants)) {
            const levels = (grants[permission] ??= {});
            const level = grant.level ?? 'allowed';
            const existing = levels[level];
            if (!existing || grant.scope === 'all_branches')
                levels[level] = grant;
            else if (existing.scope === 'named_branches') {
                const branches = new Map(
                    [...existing.branches, ...grant.branches].map((branch) => [
                        branch.id,
                        branch,
                    ]),
                );
                levels[level] = {
                    ...existing,
                    branches: [...branches.values()],
                    ...(existing.stations && {
                        stations: { ...existing.stations, ...grant.stations },
                    }),
                };
            }
        }
    }
    const rows = [];
    for (const [
        permission,
        { allowed, requires_approval: review },
    ] of Object.entries(grants)) {
        if (allowed) rows.push(grantRow(permission, allowed));
        if (!review || allowed?.scope === 'all_branches') continue;
        if (!allowed) {
            rows.push(grantRow(permission, review));
        } else if (review.scope === 'all_branches') {
            rows.push({
                ...grantRow(permission, review),
                scope: 'All other current and future branches.',
            });
        } else {
            const direct = new Set(allowed.branches.map(({ id }) => id));
            const branches = review.branches.filter(
                ({ id }) => !direct.has(id),
            );
            if (branches.length)
                rows.push(grantRow(permission, { ...review, branches }));
        }
    }
    return (
        <div className="space-y-3 text-sm">
            {roles.map((role) => (
                <div key={role.id}>
                    <p className="mb-2 font-medium">
                        {role.name}{' '}
                        <span className="font-normal text-muted-foreground">
                            #{role.id} · {templateNames[role.template]}
                        </span>
                    </p>
                    <PermissionList role={role} />
                </div>
            ))}
            {roles.length > 1 && (
                <>
                    <h3 className="font-semibold">Combined permissions</h3>
                    <PermissionRows rows={rows} />
                </>
            )}
            <p>
                Dashboard:{' '}
                {grants['dashboard:access'] ? 'Included' : 'No access'} ·
                Service: {grants['service:access'] ? 'Included' : 'No access'}
            </p>
        </div>
    );
}
