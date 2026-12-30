import { ChefHat, LayoutGrid } from 'lucide-react';
import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import AppLogo from '@/components/app-logo';
import Preparation, { type StationAccess } from '@/components/preparation';
import ServiceFloor, { type FloorProps } from '@/components/service-floor';
import { Button } from '@/components/ui/button';
import { useInitials } from '@/hooks/use-initials';
import { type AccessCheck, concealService } from '@/lib/browser-mode';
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
    saveSeating: FloorProps['saveSeating'];
    orderRequest: FloorProps['orderRequest'];
    accessCheck?: AccessCheck;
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
    saveSeating,
    orderRequest,
    accessCheck,
    children,
}: WorkspaceProps & { children: ReactNode }) {
    const initials = useInitials();
    const [selected, select] = useState<ServiceSection>();
    const gate = useRef<HTMLDialogElement>(null);
    const paused = !!accessCheck;
    const covered = paused && accessCheck !== 'updating';
    useLayoutEffect(() => {
        if (!covered) {
            concealService(false);
            return;
        }
        // Only a modal dialog can receive input while the entire document,
        // including portalled drawers, is inert. Reveal after React has
        // committed the verified floor, not when the first response arrives.
        concealService(true);
        const dialog = gate.current!;
        dialog.showModal();
        return () => {
            dialog.close();
            concealService(false);
        };
    }, [covered]);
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
                orderRequest={paused ? undefined : orderRequest}
                canOpen={canOpen}
                saveSeating={saveSeating}
            />
        ),
    });
    const active = visible.find(({ name }) => name === selected) ?? visible[0];

    return (
        <div
            data-service-workspace
            onKeyDownCapture={(event) => {
                // React capture also covers the access dialog and portalled drawers.
                if (!event.repeat || event.nativeEvent.isComposing) return;
                const target = event.target;
                if (
                    (target instanceof HTMLButtonElement &&
                        (event.key === 'Enter' || event.key === ' ')) ||
                    (target instanceof HTMLInputElement &&
                        target.form &&
                        event.key === 'Enter')
                )
                    event.preventDefault();
            }}
            className="@container/service flex min-h-svh flex-col bg-[#f6f7f8] text-[#202326] has-[section[data-preparation]]:h-dvh has-[section[data-workspace]]:h-dvh md:grid md:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] md:grid-rows-[auto_1fr] dark:bg-zinc-950 dark:text-zinc-100 has-[section[data-workspace]]:[&>nav]:hidden"
        >
            {covered &&
                typeof document !== 'undefined' &&
                createPortal(
                    <dialog
                        ref={gate}
                        data-access-check
                        aria-label="Service access"
                        className="pointer-events-auto visible m-auto max-w-sm rounded-2xl bg-background p-6 text-center text-foreground backdrop:bg-background"
                        onCancel={(event) => event.preventDefault()}
                        onPointerDown={(event) => event.stopPropagation()}
                    >
                        {accessCheck === 'checking' ? (
                            <p role="status">Checking access…</p>
                        ) : (
                            <div className="grid gap-4">
                                <p role="alert">
                                    Could not verify Service access.
                                </p>
                                <Button onClick={accessCheck.retry}>
                                    Check again
                                </Button>
                            </div>
                        )}
                    </dialog>,
                    document.body,
                )}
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
                            {!covered && initials(employee)}
                        </span>
                        <h2 className="text-sm font-semibold">
                            {!covered && employee}
                        </h2>
                    </div>
                    <div className="flex items-center gap-1 max-md:has-[[role=alert]]:col-span-full max-md:has-[[role=alert]]:justify-end [&_[data-slot=button]]:rounded-xl [&_[data-slot=button]]:max-lg:gap-1 [&_[data-slot=button]]:max-lg:px-2 [&_[data-slot=button]]:max-lg:text-xs [&_[data-slot=button]]:max-sm:size-11 [&_[data-slot=button]>span]:max-sm:sr-only [&_button]:min-h-11 [&_svg]:max-sm:size-5">
                        {children}
                    </div>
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
                                disabled={paused}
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
