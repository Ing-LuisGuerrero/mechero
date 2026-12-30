import { ChefHat, LayoutGrid } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import AppLogo from '@/components/app-logo';
import Preparation, { type StationAccess } from '@/components/preparation';
import ServiceApproval, {
    type GuestApproval,
} from '@/components/service-approval';
import ServiceFloor, { type FloorProps } from '@/components/service-floor';
import { Button } from '@/components/ui/button';
import { useInitials } from '@/hooks/use-initials';
import { visibleSections, type ServiceSection } from '@/lib/service-sections';

export type WorkspaceProps = {
    restaurant: string;
    branch: string;
    employee: string;
    sections: ServiceSection[];
    preparation?: StationAccess;
    personalSession?: string;
    terminalScreen?: string;
    tables?: FloorProps['tables'];
    canOpen?: boolean;
    approval?: GuestApproval | null;
    saveSeating: FloorProps['saveSeating'];
    orderRequest: FloorProps['orderRequest'];
};

export default function ServiceWorkspace({
    restaurant,
    branch,
    employee,
    sections,
    preparation,
    personalSession,
    terminalScreen,
    tables,
    canOpen,
    approval,
    saveSeating,
    orderRequest,
    children,
}: WorkspaceProps & { children: ReactNode }) {
    const initials = useInitials();
    const [selected, select] = useState<ServiceSection>();
    // Keep the proposed count available for Back after the server expires a request.
    const [draft, setDraft] = useState(approval);
    const [open, setOpen] = useState<string>();
    const [resume, setResume] = useState<GuestApproval>();
    const review = approval ?? draft;
    const visit =
        review &&
        tables?.find(
            ({ id, visit }) =>
                id === review.table && visit?.editableId === review.visit,
        )?.visit;
    if (approval && draft?.id !== approval.id) setDraft(approval);
    if (!approval && draft && visit?.guests === draft.guests) setDraft(null);
    const visible = visibleSections(sections, {
        Preparación: preparation && (
            <Preparation
                key={JSON.stringify(preparation)}
                access={preparation}
                session={personalSession}
                screen={terminalScreen}
            />
        ),
        Mesas: tables && (
            <ServiceFloor
                session={personalSession}
                screen={terminalScreen}
                tables={tables}
                orderRequest={orderRequest}
                canOpen={canOpen}
                saveSeating={saveSeating}
                approval={approval}
                showApproval={setOpen}
                resume={resume}
                clearResume={setResume}
            />
        ),
    });
    const active = visible.find(({ name }) => name === selected) ?? visible[0];

    return (
        <div className="@container/service flex min-h-svh flex-col bg-[#f6f7f8] text-[#202326] has-[section[data-preparation]]:h-dvh has-[section[data-workspace]]:h-dvh md:grid md:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] md:grid-rows-[auto_1fr] dark:bg-zinc-950 dark:text-zinc-100 has-[section[data-workspace]]:[&>nav]:hidden">
            <header className="grid grid-cols-[1fr_minmax(0,auto)_auto] items-center gap-x-2 gap-y-1 border-b border-zinc-200 bg-white px-2 py-1.5 sm:px-3 md:col-span-full md:row-start-1 md:grid-cols-subgrid md:gap-0 md:px-6 md:py-3 @max-[18rem]/service:grid-cols-[1fr_auto] dark:border-zinc-800 dark:bg-zinc-900">
                <div className="flex min-w-0 items-center gap-1 sm:flex-wrap sm:gap-x-4 md:col-start-1">
                    <div className="flex items-center gap-1 font-bold [&_svg]:size-6 [&_svg]:text-orange-600 max-sm:[&>span:last-child]:sr-only">
                        <AppLogo />
                    </div>
                    <div className="text-xs wrap-anywhere md:border-l md:border-zinc-200 md:pl-4">
                        <p className="text-zinc-600 dark:text-zinc-400">
                            {restaurant}
                        </p>
                        <h1 className="text-sm font-semibold">{branch}</h1>
                    </div>
                </div>
                <div className="contents md:col-start-3 md:flex md:flex-wrap md:items-center md:justify-end md:gap-x-4 md:gap-y-1">
                    <div className="flex min-w-0 items-center justify-end gap-2 wrap-anywhere @max-[18rem]/service:col-span-full @max-[18rem]/service:row-start-2 @max-[18rem]/service:justify-start @min-[18rem]/service:max-md:max-w-[31vw] @min-[18rem]/service:max-md:text-right">
                        <span
                            aria-hidden
                            className="hidden size-9 shrink-0 place-items-center rounded-full bg-orange-50 text-sm font-semibold text-orange-800 sm:grid dark:bg-orange-950 dark:text-orange-200"
                        >
                            {initials(employee)}
                        </span>
                        <h2 className="text-sm font-semibold">{employee}</h2>
                    </div>
                    <div className="flex items-center gap-1 max-md:has-[[role=alert]]:col-span-full max-md:has-[[role=alert]]:justify-end [&_[data-slot=button]]:rounded-xl [&_[data-slot=button]]:max-lg:gap-1 [&_[data-slot=button]]:max-lg:px-2 [&_[data-slot=button]]:max-lg:text-xs [&_[data-slot=button]]:max-sm:size-11 [&_[data-slot=button]>span]:max-sm:sr-only [&_button]:min-h-11 [&_svg]:max-sm:size-5">
                        {children}
                    </div>
                    {review && tables && (
                        <ServiceApproval
                            key={review.id}
                            review={review}
                            active={!!approval}
                            open={review.id === open}
                            canEdit={!!visit && visit.guests !== review.guests}
                            setOpen={(show) =>
                                setOpen(show ? review.id : undefined)
                            }
                            saveSeating={saveSeating}
                            finish={(edit) => {
                                setDraft(null);
                                setOpen(undefined);
                                if (edit) {
                                    select('Mesas');
                                    setResume(review);
                                }
                            }}
                        />
                    )}
                </div>
            </header>
            {active ? (
                <>
                    <nav
                        aria-label="Service"
                        className="sticky bottom-0 z-10 order-last flex justify-center gap-1 border-t border-zinc-200 bg-white p-2 md:static md:order-none md:col-start-2 md:row-start-1 md:self-center md:border-0 md:bg-transparent dark:border-zinc-800 dark:bg-zinc-900 md:dark:bg-transparent"
                    >
                        {visible.map(({ name }) => (
                            <Button
                                key={name}
                                variant="ghost"
                                aria-pressed={active.name === name}
                                className="h-12 flex-1 rounded-full font-semibold aria-pressed:bg-orange-50 aria-pressed:text-orange-800 md:flex-none md:has-[>svg]:px-5 dark:aria-pressed:bg-orange-950 dark:aria-pressed:text-orange-200"
                                onClick={() => select(name)}
                            >
                                {name === 'Mesas' && (
                                    <LayoutGrid className="size-5" />
                                )}
                                {name === 'Preparación' && (
                                    <ChefHat className="size-5" />
                                )}
                                {name}
                            </Button>
                        ))}
                    </nav>
                    <main className="flex min-h-0 flex-1 flex-col md:col-span-full">
                        {active.content}
                    </main>
                </>
            ) : (
                <main className="grid flex-1 place-content-center justify-items-center gap-4 p-6 text-center md:col-span-full">
                    <div className="grid size-16 place-items-center rounded-2xl border bg-card text-primary shadow-xs">
                        <LayoutGrid className="size-8" />
                    </div>
                    <h2 className="text-xl font-semibold tracking-tight sm:text-2xl">
                        Sin funciones asignadas
                    </h2>
                </main>
            )}
        </div>
    );
}
