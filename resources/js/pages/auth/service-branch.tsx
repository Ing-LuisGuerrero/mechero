import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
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
}: Omit<WorkspaceProps, 'openBill' | 'orderRequest'> & {
    session: string;
    revision: string;
}) {
    const { url } = usePage();
    const [floor, setFloor] =
        useState<Pick<WorkspaceProps, 'sections' | 'tables' | 'canOpen'>>(
            workspace,
        );
    const generation = useRef(0);
    const refreshFloor = useCallback(async () => {
        if (document.hidden) return;
        const current = ++generation.current;
        try {
            const response = await fetch(`${window.location.pathname}/bills`, {
                cache: 'no-store',
                redirect: 'error',
                signal: AbortSignal.timeout(10000),
                headers: {
                    Accept: 'application/json',
                    'X-Service-Session': session,
                },
            });
            if (!response.ok) {
                if (
                    current === generation.current &&
                    [401, 403, 409].includes(response.status)
                )
                    window.location.reload();
                return;
            }
            const result = await response.json();
            if (current === generation.current) setFloor(result);
        } catch {
            // The next session check or visible poll retries the read, never the write.
        }
    }, [session]);
    useEffect(() => {
        if (!workspace.tables) return;
        const timer = window.setInterval(refreshFloor, 15000);
        return () => {
            generation.current++;
            window.clearInterval(timer);
        };
    }, [refreshFloor, workspace.tables]);
    async function post(path: string, data: object, signal: AbortSignal) {
        const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
        const response = await fetch(`${window.location.pathname}/${path}`, {
            method: 'POST',
            signal,
            redirect: 'error',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Service-Session': session,
                'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            },
            body: JSON.stringify(data),
        });
        if (!response.ok) {
            if (
                response.status !== 422 &&
                !(path === 'orders' && response.status >= 500)
            )
                window.location.reload();
            throw new Error();
        }
        return response.json();
    }
    async function openBill(
        table: number,
        guests: number,
        signal: AbortSignal,
    ) {
        const current = ++generation.current;
        const result = await post('bills', { table, guests }, signal);
        // Keep a newer snapshot, but don't wait for a stalled read to show the opening.
        setFloor((latest) => (latest === floor ? result : latest));
        if (current !== generation.current) void refreshFloor();
        return result.opened;
    }
    return (
        <>
            <Head title="Service" />
            <ServiceWorkspace
                key={`${session}:${url}`}
                restaurant={workspace.restaurant}
                branch={workspace.branch}
                employee={workspace.employee}
                {...floor}
                openBill={openBill}
                orderRequest={(data, signal) => post('orders', data, signal)}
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
                    refreshFloor={workspace.tables ? refreshFloor : undefined}
                />
            </ServiceWorkspace>
        </>
    );
}
