import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import AreaSignOut from '@/components/area-sign-out';
import ServiceWorkspace, {
    type WorkspaceProps,
} from '@/components/service-workspace';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/service';

export default function ServiceBranch({
    session,
    revision,
    restaurant,
    branch,
    employee,
    sections,
}: WorkspaceProps & { session: string; revision: string }) {
    const { url } = usePage();
    return (
        <>
            <Head title="Service" />
            <ServiceWorkspace
                key={`${session}:${url}`}
                restaurant={restaurant}
                branch={branch}
                employee={employee}
                sections={sections}
            >
                <Button asChild variant="ghost" className="h-12">
                    <a href={index.url()}>
                        <ArrowLeftRight />
                        Switch branch
                    </a>
                </Button>
                <AreaSignOut
                    area="service"
                    session={session}
                    revision={revision}
                />
            </ServiceWorkspace>
        </>
    );
}
