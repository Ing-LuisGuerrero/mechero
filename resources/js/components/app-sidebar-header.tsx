import { usePage } from '@inertiajs/react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import AreaSignOut from '@/components/area-sign-out';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { dashboardSession, dashboard, currentTeam } = usePage().props;
    return (
        <header className="flex h-16 shrink-0 items-center gap-2 border-b px-4 md:px-6">
            <div className="flex items-center gap-2">
                <SidebarTrigger className="-ml-2 size-11" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            {dashboardSession && dashboard && currentTeam && (
                <AreaSignOut
                    area="dashboard"
                    session={dashboardSession}
                    revision={dashboard.revision}
                    restaurant={currentTeam.id}
                />
            )}
        </header>
    );
}
