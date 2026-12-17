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
    ...workspace
}: WorkspaceProps & { session: string; revision: string }) {
    const { url } = usePage();
    return (
        <>
            <Head title="Service" />
            <ServiceWorkspace key={`${session}:${url}`} {...workspace}>
                <Button asChild variant="ghost" className="h-12">
                    <a href={index.url()} title="Switch branch">
                        <ArrowLeftRight />
                        <span>Switch branch</span>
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
