import { Head, usePage } from '@inertiajs/react';
import RoleCreation from '@/components/role-creation';
import {
    RoleDetails,
    type Role,
    type Template,
} from '@/components/role-details';

export default function Roles({
    roles,
    closedBranchIds,
    templates,
    creationBranches,
}: {
    roles: Role[];
    closedBranchIds: number[];
    templates: Template[];
    creationBranches:
        | { id: number; name: string; stations: Record<string, string> }[]
        | null;
}) {
    const { currentTeam, dashboard } = usePage().props;
    const closed = new Set(closedBranchIds);
    return (
        <main className="w-full max-w-4xl space-y-8 p-6 md:p-10">
            <Head title="Roles" />
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam?.name}
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">Roles</h1>
                <p className="text-sm text-muted-foreground">
                    Each role keeps the permissions and scope set when it was
                    created.
                </p>
            </header>
            {creationBranches && (
                <RoleCreation
                    key={dashboard!.binding}
                    branches={creationBranches}
                    templates={templates}
                />
            )}
            <section className="space-y-3">
                <h2 className="text-lg font-semibold">Restaurant roles</h2>
                <div className="divide-y rounded-xl border bg-card px-5">
                    {roles.map((role) => (
                        <RoleDetails
                            key={role.id}
                            role={role}
                            closed={closed}
                        />
                    ))}
                    {!roles.length && (
                        <p className="py-5 text-sm text-muted-foreground">
                            No roles have been created for this restaurant.
                        </p>
                    )}
                </div>
            </section>
            <section className="space-y-3">
                <h2 className="text-lg font-semibold">Role templates</h2>
                <div className="divide-y rounded-xl border bg-card px-5">
                    {templates.map((template) => (
                        <RoleDetails key={template.template} role={template} />
                    ))}
                </div>
            </section>
        </main>
    );
}
