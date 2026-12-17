import { LayoutGrid } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import AppLogo from '@/components/app-logo';
import ServiceFloor, { type FloorTable } from '@/components/service-floor';
import { Button } from '@/components/ui/button';
import { useInitials } from '@/hooks/use-initials';
import { visibleSections, type ServiceSection } from '@/lib/service-sections';

export type WorkspaceProps = {
    restaurant: string;
    branch: string;
    employee: string;
    sections: ServiceSection[];
    tables?: FloorTable[];
};

export default function ServiceWorkspace({
    restaurant,
    branch,
    employee,
    sections,
    tables,
    children,
}: WorkspaceProps & { children: ReactNode }) {
    const initials = useInitials();
    const [selected, select] = useState<ServiceSection>();
    const visible = visibleSections(sections, {
        Mesas: tables && <ServiceFloor tables={tables} />,
    });
    const active = visible.find(({ name }) => name === selected) ?? visible[0];

    return (
        <div className="flex min-h-svh flex-col bg-[#f6f7f8] text-[#202326] md:grid md:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] md:grid-rows-[auto_1fr] dark:bg-zinc-950 dark:text-zinc-100">
            <header className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-zinc-200 bg-white px-3 py-2 md:col-span-full md:row-start-1 md:grid md:grid-cols-subgrid md:gap-0 md:px-6 md:py-3 dark:border-zinc-800 dark:bg-zinc-900">
                <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1 md:col-start-1">
                    <div className="flex items-center gap-1 font-bold [&_svg]:size-6 [&_svg]:text-orange-600">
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
                    <div className="flex max-w-[48%] min-w-0 items-center gap-2 wrap-anywhere md:max-w-full">
                        <span
                            aria-hidden
                            className="grid size-9 shrink-0 place-items-center rounded-full bg-orange-50 text-sm font-semibold text-orange-800 dark:bg-orange-950 dark:text-orange-200"
                        >
                            {initials(employee)}
                        </span>
                        <h2 className="text-sm font-semibold">{employee}</h2>
                    </div>
                    <div className="flex w-full flex-wrap items-center justify-between gap-1 md:w-auto [&_[data-slot=button]]:rounded-xl [&_[data-slot=button]]:max-lg:gap-1 [&_[data-slot=button]]:max-lg:px-2 [&_[data-slot=button]]:max-lg:text-xs [&_button]:min-h-11">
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
                                aria-pressed={active.name === name}
                                className="h-12 flex-1 rounded-full font-semibold aria-pressed:bg-orange-50 aria-pressed:text-orange-800 md:flex-none md:has-[>svg]:px-5 dark:aria-pressed:bg-orange-950 dark:aria-pressed:text-orange-200"
                                onClick={() => select(name)}
                            >
                                {name === 'Mesas' && (
                                    <LayoutGrid className="size-5" />
                                )}
                                {name}
                            </Button>
                        ))}
                    </nav>
                    <main className="flex flex-1 flex-col md:col-span-full">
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
