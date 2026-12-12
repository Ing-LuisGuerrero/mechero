import AreaLogin from '@/components/area-login';

export default function ServiceLogin() {
    return <AreaLogin area="service" />;
}

ServiceLogin.layout = {
    title: 'Sign in to Service',
    description: 'Use your own account on this personal device.',
};
