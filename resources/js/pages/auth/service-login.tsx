import AreaLogin from '@/components/area-login';

export default function ServiceLogin({ destination }: { destination: string }) {
    return (
        <>
            <AreaLogin area="service" destination={destination} />
            <a
                className="block border-t pt-4 text-center text-sm font-medium underline underline-offset-4"
                href="/terminal"
            >
                Set up a shared terminal
            </a>
        </>
    );
}

ServiceLogin.layout = {
    title: 'Sign in to Service',
    description: 'Use your own account on this personal device.',
};
