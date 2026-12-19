import {
    PermissionList,
    templateNames,
    type Role,
} from '@/components/role-details';

export default function ReactivationRoles({ roles }: { roles: Role[] }) {
    const grants: Role['grants'] = {};
    for (const role of roles) {
        for (const [permission, grant] of Object.entries(role.grants)) {
            const existing = grants[permission];
            if (!existing || grant.scope === 'all_branches')
                grants[permission] = grant;
            else if (existing.scope === 'named_branches') {
                const branches = new Map(
                    [...existing.branches, ...grant.branches].map((branch) => [
                        branch.id,
                        branch,
                    ]),
                );
                grants[permission] = {
                    scope: 'named_branches',
                    branches: [...branches.values()],
                    ...(existing.stations && {
                        stations: { ...existing.stations, ...grant.stations },
                    }),
                };
            }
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
                    <PermissionList role={{ grants }} />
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
