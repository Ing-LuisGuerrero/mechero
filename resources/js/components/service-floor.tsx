import { LayoutGrid, List, Users } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type FloorTable = {
    name: string;
    capacity: number | null;
    zone: string | null;
};

export default function ServiceFloor({ tables }: { tables: FloorTable[] }) {
    const [list, setList] = useState(false);
    const [selected, setSelected] = useState<string | null>();
    const groups = Map.groupBy(tables, (table) => table.zone);
    const zones = [...groups.keys()].sort((a, b) =>
        a === null
            ? 1
            : b === null
              ? -1
              : a.localeCompare(b, undefined, { numeric: true }),
    );
    const filtered = selected !== undefined && groups.has(selected);
    const count = filtered ? groups.get(selected)!.length : tables.length;

    return (
        <div className="mx-auto max-w-7xl space-y-6 px-4 py-6 md:px-6">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h2 className="text-2xl font-semibold tracking-tight">
                        Tables
                    </h2>
                    <p role="status" className="text-sm text-muted-foreground">
                        {count} free / {count} total
                    </p>
                </div>
                {tables.length > 0 && (
                    <div
                        role="group"
                        aria-label="Table view"
                        className="flex rounded-xl border bg-card p-1"
                    >
                        <Button
                            variant={list ? 'ghost' : 'secondary'}
                            aria-pressed={!list}
                            className="h-11"
                            onClick={() => setList(false)}
                        >
                            <LayoutGrid /> Floor
                        </Button>
                        <Button
                            variant={list ? 'secondary' : 'ghost'}
                            aria-pressed={list}
                            className="h-11"
                            onClick={() => setList(true)}
                        >
                            <List /> List
                        </Button>
                    </div>
                )}
            </div>
            {tables.length === 0 && (
                <p className="rounded-xl border border-dashed py-16 text-center text-muted-foreground">
                    No active tables at this branch.
                </p>
            )}
            {zones.length > 1 && (
                <div
                    role="group"
                    aria-label="Filter by zone"
                    className="flex flex-wrap gap-2"
                >
                    <Button
                        variant={filtered ? 'outline' : 'default'}
                        className="h-11 rounded-full"
                        aria-pressed={!filtered}
                        onClick={() => setSelected(undefined)}
                    >
                        All zones
                    </Button>
                    {zones.map((zone) => (
                        <Button
                            key={JSON.stringify(zone)}
                            variant={selected === zone ? 'default' : 'outline'}
                            className="h-auto min-h-11 max-w-full rounded-full wrap-anywhere whitespace-normal"
                            aria-pressed={selected === zone}
                            onClick={() => setSelected(zone)}
                        >
                            {zone ?? 'No zone'}
                        </Button>
                    ))}
                </div>
            )}
            {zones
                .filter((zone) => !filtered || zone === selected)
                .map((zone) => (
                    <section key={JSON.stringify(zone)} className="space-y-3">
                        <h3 className="font-semibold wrap-anywhere">
                            {zone ?? 'No zone'}
                        </h3>
                        <ul
                            className={
                                list
                                    ? 'divide-y rounded-xl border bg-card'
                                    : 'grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5 xl:grid-cols-6'
                            }
                        >
                            {groups.get(zone)!.map(({ name, capacity }) => (
                                <li
                                    key={name}
                                    className={cn(
                                        'flex items-center gap-2 p-4',
                                        list
                                            ? 'min-h-16 sm:gap-6'
                                            : 'min-h-36 flex-col justify-center rounded-xl border bg-card text-center shadow-xs',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'font-semibold wrap-anywhere',
                                            list ? 'flex-1' : 'text-2xl',
                                        )}
                                    >
                                        {name}
                                    </span>
                                    {capacity !== null && (
                                        <span className="flex shrink-0 items-center gap-1.5 text-sm text-muted-foreground">
                                            <Users className="size-4" />{' '}
                                            {capacity}{' '}
                                            {capacity === 1 ? 'seat' : 'seats'}
                                        </span>
                                    )}
                                    <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-medium text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">
                                        <span className="size-2 rounded-full bg-emerald-600 dark:bg-emerald-400" />{' '}
                                        Free
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
        </div>
    );
}
