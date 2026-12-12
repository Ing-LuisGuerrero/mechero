import AreaLogin from '@/components/area-login';

export default function DashboardLogin() {
    return <AreaLogin area="dashboard" />;
}

DashboardLogin.layout = {
    title: 'Sign in to Dashboard',
    description: 'Sign in separately to manage your restaurants.',
};
