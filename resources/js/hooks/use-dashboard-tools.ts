import { usePage } from '@inertiajs/react';
import { Mail, Monitor, ShieldCheck, Users, Utensils } from 'lucide-react';
import { employees, roles, terminalManagement } from '@/routes';
import { index as invitations } from '@/routes/employee-invitations';
import { index as products } from '@/routes/products';

export function useDashboardTools() {
    const { dashboard, currentTeam } = usePage().props;
    const tools = [];
    if (!dashboard || !currentTeam) return [];
    if (dashboard.catalog) {
        tools.push({
            title: 'Products',
            href: products.url(currentTeam.slug),
            icon: Utensils,
            description: dashboard.readOnly
                ? 'View saved products. This restaurant is read-only.'
                : 'Manage drafts and publish menu updates.',
        });
    }
    if (dashboard.employees) {
        tools.push({
            title: 'Employees',
            href: employees.url(currentTeam.slug),
            icon: Users,
            description: 'View employment status and assigned roles.',
        });
    }
    if (dashboard.invitations) {
        tools.push({
            title: 'Invitations',
            href: invitations.url(currentTeam.slug),
            icon: Mail,
            description: 'Employee invitations and deadlines.',
        });
    }
    if (dashboard.roles) {
        tools.push({
            title: 'Roles',
            href: roles.url(currentTeam.slug),
            icon: ShieldCheck,
            description: 'Compare roles, permissions and branch access.',
        });
    }
    if (dashboard.terminals) {
        tools.push({
            title: 'Terminals',
            href: terminalManagement.url(currentTeam.slug),
            icon: Monitor,
            description: 'Check shared devices or revoke access by branch.',
        });
    }
    return tools;
}
