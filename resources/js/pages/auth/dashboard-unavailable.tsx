import { Head } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { restaurants } from '@/routes';

export default function DashboardUnavailable() {
    return (
        <>
            <Head title="Access unavailable" />
            <Button asChild className="w-full">
                <a href={restaurants.url()}>Choose a restaurant</a>
            </Button>
        </>
    );
}

DashboardUnavailable.layout = {
    title: 'Access unavailable',
    description:
        'Your session or permissions may have changed. Choose a restaurant to continue.',
};
