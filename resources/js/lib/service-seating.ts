import type { WorkspaceProps } from '@/components/service-workspace';

export type Floor = Pick<
    WorkspaceProps,
    'sections' | 'tables' | 'canOpen' | 'preparation' | 'approval'
> & { hiddenTableVersions?: Record<number, number> };

// Requests can reach the server in a different order and concurrent writes
// can each see only their own cancellation. Compare occupancy per table.
export function withNewerSeating<T extends Floor>(floor: T, other: Floor): T {
    if (!floor.tables || !other.tables || floor.canOpen !== other.canOpen)
        return floor;
    const visible = new Map(floor.tables.map((row) => [row.id, row]));
    const hidden = { ...floor.hiddenTableVersions };
    const version = (id: number) =>
        visible.get(id)?.seatingVersion ?? hidden[id] ?? 0;
    let changed = false;
    let added = false;
    for (const [key, value] of Object.entries(
        other.hiddenTableVersions ?? {},
    )) {
        const id = Number(key);
        if (value <= version(id)) continue;
        visible.delete(id);
        hidden[id] = value;
        changed = true;
    }
    for (const row of other.tables) {
        if (row.seatingVersion <= version(row.id)) continue;
        added ||= !visible.has(row.id);
        visible.set(row.id, row);
        delete hidden[row.id];
        changed = true;
    }
    if (!changed) return floor;
    const tables = [...visible.values()];
    if (added)
        tables.sort((a, b) =>
            a.name.localeCompare(b.name, undefined, { numeric: true }),
        );
    return { ...floor, tables, hiddenTableVersions: hidden };
}
