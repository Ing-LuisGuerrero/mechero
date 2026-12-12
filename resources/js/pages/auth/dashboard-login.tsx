import AreaLogin from '@/components/area-login';

export default function DashboardLogin({
    destination,
}: {
    destination: string;
}) {
    return <AreaLogin area="dashboard" destination={destination} />;
}

DashboardLogin.layout = {
    title: 'Sign in to Dashboard',
    description: 'Sign in separately to manage your restaurants.',
};
