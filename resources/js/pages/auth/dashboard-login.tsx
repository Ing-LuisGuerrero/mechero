import AreaLogin from '@/components/area-login';

export default function DashboardLogin({
    destination,
}: {
    destination: string;
}) {
    const fragment = typeof window === 'undefined' ? '' : location.hash;
    return (
        <AreaLogin
            area="dashboard"
            destination={
                destination +
                (/^#pair=[A-F0-9]{12}$/.test(fragment) ? fragment : '')
            }
        />
    );
}

DashboardLogin.layout = {
    title: 'Sign in to Dashboard',
    description: 'Sign in separately to manage your restaurants.',
};
