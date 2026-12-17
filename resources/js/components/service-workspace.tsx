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
        <div className="flex min-h-svh flex-col bg-muted/40">
            <header className="flex flex-wrap items-center gap-x-6 gap-y-4 border-b bg-card px-4 py-4 md:px-6">
                <div className="flex items-center gap-1">
                    <AppLogo />
                </div>
                <div className="order-2 w-full wrap-anywhere md:order-none md:w-auto md:flex-1 md:border-l md:pl-6">
                    <p className="text-sm text-muted-foreground">
                        {restaurant}
                    </p>
                    <h1 className="text-lg font-semibold">{branch}</h1>
                </div>
                <div className="ml-auto flex min-w-0 items-center gap-2 wrap-anywhere">
                    <span
                        aria-hidden
                        className="grid size-10 shrink-0 place-items-center rounded-full bg-primary/10 text-sm font-semibold text-primary"
                    >
                        {initials(employee)}
                    </span>
                    <h2 className="font-medium">{employee}</h2>
                </div>
                <div className="order-3 flex w-full flex-wrap items-center justify-between gap-2 lg:w-auto [&_button]:min-h-12">
                    {children}
                </div>
            </header>
            {active ? (
                <>
                    <nav
                        aria-label="Service"
                        className="sticky bottom-0 order-last flex gap-1 border-t bg-card p-2 md:static md:order-none md:border-t-0 md:border-b md:px-6"
                    >
                        {visible.map(({ name }) => (
                            <Button
                                key={name}
                                variant={
                                    active.name === name ? 'default' : 'ghost'
                                }
                                aria-pressed={active.name === name}
                                className="h-12 flex-1 px-1 text-xs md:flex-none md:px-5 md:text-base"
                                onClick={() => select(name)}
                            >
                                {name}
                            </Button>
                        ))}
                    </nav>
                    <main className="flex-1">{active.content}</main>
                </>
            ) : (
                <main className="grid flex-1 place-content-center justify-items-center gap-4 p-6 text-center">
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
