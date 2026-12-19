import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import AreaSignOut from '@/components/area-sign-out';
import type { Seating } from '@/components/service-floor';
import ServiceWorkspace, {
    type WorkspaceProps,
} from '@/components/service-workspace';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/service';

export default function ServiceBranch({
    session,
    revision,
    ...workspace
}: Omit<WorkspaceProps, 'saveSeating' | 'orderRequest'> & {
    session: string;
    revision: string;
}) {
    const { url } = usePage();
    const [floor, setFloor] =
        useState<
            Pick<
                WorkspaceProps,
                'sections' | 'tables' | 'canOpen' | 'preparation'
            >
        >(workspace);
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
        const timer = window.setInterval(refreshFloor, 15000);
        return () => {
            generation.current++;
            window.clearInterval(timer);
        };
    }, [refreshFloor]);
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
            if (path === 'orders' && response.status >= 500) throw response;
            if (response.status !== 422) window.location.reload();
            throw new Error();
        }
        return response.json();
    }
    async function saveSeating(party: Seating, signal: AbortSignal) {
        const current = ++generation.current;
        const result = await post('bills', party, signal);
        // Keep a newer snapshot, but don't wait for a stalled read to show the change.
        setFloor((latest) => (latest === floor ? result : latest));
        if (current !== generation.current) void refreshFloor();
        return result.updated ?? result.opened;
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
                personalSession={session}
                saveSeating={saveSeating}
                orderRequest={async (data, signal) => {
                    const orders = await post('orders', data, signal);
                    const table = floor.tables?.find(
                        (row) => row.bill?.id === data.bill,
                    );
                    if (
                        !signal.aborted &&
                        table &&
                        !!table.visit?.awaitingPayment !==
                            orders.awaitingPayment
                    ) {
                        // Apply the ticket identity before accepting new input. A late
                        // floor refresh for this transition must not remount the menu.
                        setFloor((latest) => ({
                            ...latest,
                            tables: latest.tables?.map((row) =>
                                row.bill?.id === data.bill && row.visit
                                    ? {
                                          ...row,
                                          orderBill: orders.canOrder
                                              ? data.bill
                                              : undefined,
                                          visit: {
                                              ...row.visit,
                                              awaitingPayment:
                                                  orders.awaitingPayment ||
                                                  undefined,
                                              editableId: undefined,
                                          },
                                      }
                                    : row,
                            ),
                        }));
                        void refreshFloor();
                    }
                    return orders;
                }}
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
                    refreshFloor={refreshFloor}
                />
            </ServiceWorkspace>
        </>
    );
}
