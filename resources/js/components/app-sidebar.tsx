import { Link, usePage } from '@inertiajs/react';
import { LayoutGrid, Store, Utensils } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { TeamSwitcher } from '@/components/team-switcher';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard, restaurants } from '@/routes';
import { index as products } from '@/routes/products';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const page = usePage();
    const dashboardUrl =
        page.props.dashboard && page.props.currentTeam
            ? dashboard(page.props.currentTeam.slug)
            : restaurants();

    const mainNavItems: NavItem[] = [
        {
            title: 'Dashboard',
            href: dashboardUrl,
            icon: LayoutGrid,
        },
    ];

    if (page.props.dashboard?.catalog && page.props.currentTeam) {
        mainNavItems.push({
            title: 'Products',
            href: products(page.props.currentTeam.slug),
            icon: Utensils,
        });
    }

    return (
        <Sidebar collapsible="icon">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            size="lg"
                            tooltip={page.props.name}
                            asChild
                        >
                            <Link href={dashboardUrl}>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <SidebarMenu>
                    <SidebarMenuItem>
                        {page.props.dashboard ? (
                            <SidebarMenuButton
                                asChild
                                tooltip="Choose a restaurant"
                            >
                                <a href={restaurants.url()}>
                                    <Store />
                                    <span className="truncate">
                                        {page.props.currentTeam?.name}
                                    </span>
                                </a>
                            </SidebarMenuButton>
                        ) : (
                            <TeamSwitcher />
                        )}
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            {!page.props.dashboard && (
                <SidebarFooter>
                    <NavUser />
                </SidebarFooter>
            )}
        </Sidebar>
    );
}
