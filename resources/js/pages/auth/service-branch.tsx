import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import { useState } from 'react';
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
}: Omit<WorkspaceProps, 'openBill'> & { session: string; revision: string }) {
    const { url } = usePage();
    const [floor, setFloor] = useState(workspace.tables);
    async function openBill(table: number, guests: number) {
        const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
        const response = await fetch(`${window.location.pathname}/bills`, {
            method: 'POST',
            redirect: 'error',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Service-Session': session,
                'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            },
            body: JSON.stringify({ table, guests }),
        });
        if (!response.ok) {
            if (response.status !== 422) window.location.reload();
            throw new Error();
        }
        const result = await response.json();
        setFloor(result.tables);
        return result.opened;
    }
    return (
        <>
            <Head title="Service" />
            <ServiceWorkspace
                key={`${session}:${url}`}
                {...workspace}
                tables={floor}
                openBill={openBill}
            >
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
