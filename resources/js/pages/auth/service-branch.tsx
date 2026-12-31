import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import AreaSignOut from '@/components/area-sign-out';
import type {
    ApprovalState,
    SaveSeating,
    SeatingResult,
} from '@/components/service-approval';
import ServiceWorkspace, {
    type WorkspaceProps,
} from '@/components/service-workspace';
import { Button } from '@/components/ui/button';
import { type Floor, withNewerSeating } from '@/lib/service-seating';
import { index } from '@/routes/service';

export default function ServiceBranch({
    session,
    revision,
    approval: initialApproval,
    ...workspace
}: Omit<WorkspaceProps, 'saveSeating' | 'orderRequest'> & {
    session: string;
    revision: string;
}) {
    const { url } = usePage();
    const [floor, setFloor] = useState<Floor>(workspace);
    const [approval, setApproval] = useState(initialApproval);
    const generation = useRef(0);
    const invalidated = useRef(0);
    const refreshFloor = useCallback(async () => {
        if (document.hidden) return;
        const current = ++generation.current;
        const started = Date.now();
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
            const { approval, ...snapshot }: Floor & ApprovalState =
                await response.json();
            if (current <= invalidated.current) return;
            const newestRequest = current === generation.current;
            if (newestRequest)
                setApproval(
                    approval && { ...approval, requestStarted: started },
                );
            setFloor((latest) =>
                newestRequest
                    ? withNewerSeating(snapshot, latest)
                    : withNewerSeating(latest, snapshot),
            );
        } catch {
            // The next session check or visible poll retries the read, never the write.
        }
    }, [session]);
    useEffect(() => {
        const timer = window.setInterval(refreshFloor, 15000);
        return () => {
            invalidated.current = ++generation.current;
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
            if ('action' in data && data.action === 'cancel') {
                // The bill may have ended while the next party started ordering.
                if (response.status === 403) void refreshFloor();
                if (response.status === 403 || response.status === 422)
                    throw response;
            }
            if (
                (path === 'approvals' || 'visit' in data) &&
                (response.status === 429 || response.status >= 500)
            )
                throw response;
            if (path === 'orders' && response.status >= 500) throw response;
            if (response.status !== 422) window.location.reload();
            throw new Error();
        }
        return response.json();
    }
    function applyFloor(result: Floor, current: number) {
        // Keep a newer snapshot, but don't wait for a stalled read to show the change.
        setFloor((latest) =>
            latest === floor ? result : withNewerSeating(latest, result),
        );
        if (current !== generation.current) void refreshFloor();
    }
    const saveSeating: SaveSeating = async (party, signal) => {
        const current = ++generation.current;
        const started = Date.now();
        const response: Floor & SeatingResult = await post(
            'approval' in party ? 'approvals' : 'bills',
            party,
            signal,
        );
        // Requesting approval does not advance the table's seating version.
        const { approval, ...snapshot } = response;
        setApproval(approval && { ...approval, requestStarted: started });
        applyFloor(snapshot, current);
        return response;
    };
    return (
        <>
            <Head title="Service" />
            <ServiceWorkspace
                key={`${session}:${url}`}
                restaurant={workspace.restaurant}
                branch={workspace.branch}
                employee={workspace.employee}
                {...floor}
                approval={approval}
                personalSession={session}
                saveSeating={saveSeating}
                orderRequest={async (data, signal) => {
                    if (data.action === 'cancel') generation.current++;
                    const current = generation.current;
                    const orders = await post('orders', data, signal);
                    if (orders.cancelled) {
                        applyFloor(orders.floor, current);
                        return orders;
                    }
                    const table = floor.tables?.find(
                        (row) => row.bill?.id === data.bill,
                    );
                    if (
                        !signal.aborted &&
                        table &&
                        (orders.seatingVersion > table.seatingVersion ||
                            table.name !== orders.tableName ||
                            !!table.visit?.awaitingPayment !==
                                orders.awaitingPayment)
                    ) {
                        // Apply the ticket identity before accepting new input. A late
                        // floor refresh for this transition must not remount the menu.
                        setFloor((latest) => ({
                            ...latest,
                            tables: latest.tables?.map((row) =>
                                row.bill?.id === data.bill &&
                                row.visit &&
                                orders.seatingVersion >= row.seatingVersion &&
                                (row.name === table.name ||
                                    orders.seatingVersion > row.seatingVersion)
                                    ? {
                                          ...row,
                                          name: orders.tableName,
                                          seatingVersion: orders.seatingVersion,
                                          orderBill: orders.canOrder
                                              ? data.bill
                                              : undefined,
                                          visit: {
                                              ...row.visit,
                                              guests: orders.guests,
                                              awaitingPayment:
                                                  orders.awaitingPayment ||
                                                  undefined,
                                              editableId: orders.awaitingPayment
                                                  ? undefined
                                                  : row.visit.editableId,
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
