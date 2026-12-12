import { Head } from '@inertiajs/react';
import { MapPin } from 'lucide-react';
import AreaSignOut from '@/components/area-sign-out';
import { index } from '@/routes/service';

export default function ServiceBranch({
    restaurant,
    branch,
    session,
    revision,
}: {
    restaurant: string;
    branch: string;
    session: string;
    revision: string;
}) {
    return (
        <>
            <Head title="Service" />
            <div className="flex items-center gap-3 rounded-lg border p-4">
                <MapPin className="size-5 shrink-0 text-muted-foreground" />
                <div className="wrap-anywhere">
                    <p className="text-sm text-muted-foreground">
                        {restaurant}
                    </p>
                    <h2 className="font-medium">{branch}</h2>
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <a
                    href={index.url()}
                    className="text-sm underline underline-offset-4"
                >
                    Switch branch
                </a>
                <AreaSignOut
                    area="service"
                    session={session}
                    revision={revision}
                />
            </div>
        </>
    );
}

ServiceBranch.layout = {
    title: 'Service',
    description: 'Your current restaurant and branch.',
};
