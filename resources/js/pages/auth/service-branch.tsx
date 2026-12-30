import { Head, usePage } from '@inertiajs/react';
import { ArrowLeftRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import AreaSignOut from '@/components/area-sign-out';
import type { FloorTable, Seating } from '@/components/service-floor';
import ServiceWorkspace, {
    type WorkspaceProps,
} from '@/components/service-workspace';
import { Button } from '@/components/ui/button';
import type { OrderRequest } from '@/lib/bill-state';
import type { AccessCheck } from '@/lib/browser-mode';
import { type Floor, withNewerSeating } from '@/lib/service-seating';
import { index } from '@/routes/service';

export default function ServiceBranch({
    session,
    revision,
    ...workspace
}: Floor &
    Pick<WorkspaceProps, 'restaurant' | 'branch' | 'employee'> & {
        session: string;
        revision: string;
    }) {
    const { url } = usePage();
    const [floor, setFloor] = useState<Floor>(workspace);
    const [accessCheck, setAccessCheck] = useState<AccessCheck | undefined>(
        'checking',
    );
    const generation = useRef(0);
    const invalidated = useRef(0);
    const recheck = useRef<() => void>(undefined);
    const refreshFloor = useCallback(
        async (verify = false) => {
            if (document.hidden || (!verify && document.body.inert))
                return false;
            if (verify) invalidated.current = generation.current;
            const current = ++generation.current;
            try {
                const response = await fetch(
                    `${window.location.pathname}/bills`,
                    {
                        cache: 'no-store',
                        redirect: 'error',
                        signal: AbortSignal.timeout(10000),
                        headers: {
                            Accept: 'application/json',
                            'X-Service-Session': session,
                        },
                    },
                );
                if (!response.ok) {
                    if (
                        current === generation.current &&
                        [401, 403, 409].includes(response.status)
                    )
                        window.location.reload();
                    return false;
                }
                const result: Floor = await response.json();
                if (
                    current <= invalidated.current ||
                    document.hidden ||
                    (!verify && document.body.inert)
                )
                    return false;
                const newestRequest = current === generation.current;
                setFloor((latest) =>
                    newestRequest
                        ? withNewerSeating(result, latest)
                        : withNewerSeating(latest, result),
                );
                return true;
            } catch {
                // The next session check or visible poll retries the read, never the write.
                return false;
            }
        },
        [session],
    );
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
            if (
                response.status === 403 &&
                'action' in data &&
                data.action === 'cancel'
            ) {
                // Another tab may have ended this visit. Recheck access without
                // reloading over unsaved edits to the next bill.
                recheck.current?.();
                throw response;
            }
            if (
                response.status === 422 ||
                (path === 'orders' && response.status >= 500)
            )
                throw response;
            window.location.reload();
            throw new Error();
        }
        return response.json();
    }
    // A poll during a write may already have seen the next party. Merge the
    // receipt immediately rather than waiting for another floor read.
    function applyFloor(result: Floor, current: number) {
        setFloor((latest) =>
            latest === floor ? result : withNewerSeating(latest, result),
        );
        if (current !== generation.current) void refreshFloor();
    }
    async function saveSeating(party: Seating, signal: AbortSignal) {
        // A read started before Save can already see a replacement visit.
        const current = ++generation.current;
        const result = await post('bills', party, signal);
        signal.throwIfAborted();
        applyFloor(result, current);
        return (result.updated ?? result.opened)
            ? ('confirmed' as const)
            : ('rejected' as const);
    }
    const orderRequest: OrderRequest = async (data, signal) => {
        // Even a read started before cancellation can see the next visit.
        if (data.action === 'cancel') generation.current++;
        const current = generation.current;
        const orders = await post('orders', data, signal);
        signal.throwIfAborted();
        if (orders.cancelled) {
            applyFloor(orders.floor, current);
            return orders;
        }

        const sameBill = (row: FloorTable) =>
            (row.orderBill ?? row.bill?.id) === data.bill;
        const initial = floor.tables?.find(sameBill);
        const orderBill = orders.canOrder ? data.bill : undefined;
        setFloor((latest) => {
            const table = latest.tables?.find(sameBill);
            if (!table?.visit || orders.seatingVersion < table.seatingVersion)
                return latest;
            // Names and permissions can change without a new seating version.
            // Don't undo a change the floor already saw while the ticket loaded.
            if (
                orders.seatingVersion === table.seatingVersion &&
                (table.orderBill !== initial?.orderBill ||
                    table.name !== initial?.name ||
                    (table.orderBill === orderBill &&
                        table.name === orders.tableName))
            )
                return latest;
            const updated = {
                ...table,
                name: orders.tableName,
                seatingVersion: orders.seatingVersion,
                orderBill,
                visit: {
                    ...table.visit,
                    guests: orders.guests,
                    awaitingPayment: orders.awaitingPayment || undefined,
                    editableId: orders.awaitingPayment
                        ? undefined
                        : table.visit.editableId,
                },
            };
            return {
                ...latest,
                tables: latest.tables?.map((row) =>
                    row === table ? updated : row,
                ),
            };
        });
        // Only the floor can refresh other affected tables and guest editing.
        if (
            initial?.visit &&
            orders.seatingVersion >= initial.seatingVersion &&
            (initial.orderBill !== orderBill ||
                initial.name !== orders.tableName ||
                !!initial.visit.awaitingPayment !== orders.awaitingPayment)
        )
            void refreshFloor();
        return orders;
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
                personalSession={session}
                saveSeating={saveSeating}
                accessCheck={accessCheck}
                orderRequest={orderRequest}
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
                    setAccessCheck={setAccessCheck}
                    recheck={recheck}
                />
            </ServiceWorkspace>
        </>
    );
}
