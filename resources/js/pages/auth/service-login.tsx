import AreaLogin from '@/components/area-login';

export default function ServiceLogin({ destination }: { destination: string }) {
    return <AreaLogin area="service" destination={destination} />;
}

ServiceLogin.layout = {
    title: 'Sign in to Service',
    description: 'Use your own account on this personal device.',
};
