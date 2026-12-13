import { useForm } from '@inertiajs/react';
import { Armchair, LayoutGrid } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    confirmTableZone,
    confirmZone,
    discardZoneDraft,
    tableZoneDraft,
    unqueueTableZone,
    unqueueZone,
    zoneDraft,
} from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';
import ResourceDialog, {
    availability,
    ChangeTiming,
    type PhysicalZone,
    zoneLabel,
} from './resource-dialog';
import type { DiningTable } from './tables-dialog';

type Action =
    | { kind: 'name'; zone?: PhysicalZone }
    | { kind: 'delete' | 'discard'; zone: PhysicalZone }
    | { kind: 'move'; table: DiningTable }
    | { kind: 'review' | 'remove'; zone: PhysicalZone }
    | { kind: 'review' | 'remove'; table: DiningTable };

type ListProps = {
    branch: ServiceSetup;
    editable: boolean;
    open: (action: Action) => void;
};

function ZoneList({ branch, editable, open }: ListProps) {
    if (!branch.zones.length)
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <LayoutGrid className="mx-auto mb-2 size-6 text-muted-foreground" />
                <p className="font-medium">No physical zones yet</p>
                <p className="mt-1 text-muted-foreground">
                    Group tables by location, like Patio or Dining room. Zones
                    are optional and don’t affect food preparation.
                </p>
            </div>
        );
    return (
        <ul className="divide-y">
            {branch.zones.map((zone) => {
                const members = branch.tables.filter(
                    (table) => table.zoneId === zone.id,
                );
                const deleting =
                    zone.draft?.name === null || zone.queued?.name === null;
                const canDiscard =
                    zone.name !== null || zone.queued || zone.canDeleteNow;
                return (
                    <li
                        key={zone.id}
                        className="space-y-3 py-4 wrap-anywhere first:pt-0 last:pb-0"
                    >
                        <div className="space-y-1">
                            <div className="flex items-baseline justify-between gap-3">
                                <h3 className="font-semibold">
                                    {zone.name ??
                                        zone.queued?.name ??
                                        zone.draft?.name}
                                </h3>
                                <span className="shrink-0 text-xs text-muted-foreground">
                                    {members.length}{' '}
                                    {members.length === 1 ? 'table' : 'tables'}
                                </span>
                            </div>
                            {members.length > 0 && (
                                <p>
                                    {members
                                        .map((table) => table.name)
                                        .join(' · ')}
                                </p>
                            )}
                            <p className="text-xs text-muted-foreground">
                                {zone.appliedAt
                                    ? `Applied ${zone.appliedAt}`
                                    : 'Not applied'}
                            </p>
                            {zone.queued && (
                                <p className="font-medium text-sky-800 dark:text-sky-300">
                                    Queued → {zone.queued.name ?? 'Delete zone'}
                                </p>
                            )}
                            {zone.draft && (
                                <p className="font-medium">
                                    Draft → {zone.draft.name ?? 'Delete zone'}
                                </p>
                            )}
                            {deleting && !zone.canDeleteAtCutoff && (
                                <p className="text-destructive">
                                    Move all tables out before deleting this
                                    zone.
                                </p>
                            )}
                            {!canDiscard && (
                                <p className="text-muted-foreground">
                                    Remove pending table moves before discarding
                                    this zone.
                                </p>
                            )}
                        </div>
                        {editable && (
                            <div className="flex flex-wrap gap-2">
                                {!deleting && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            open({ kind: 'name', zone })
                                        }
                                    >
                                        {zone.draft ? 'Edit draft' : 'Rename'}
                                    </Button>
                                )}
                                {!zone.draft && !zone.queued && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            open({ kind: 'delete', zone })
                                        }
                                    >
                                        Delete
                                    </Button>
                                )}
                                {zone.queued && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            open({ kind: 'remove', zone })
                                        }
                                    >
                                        Remove from queue
                                    </Button>
                                )}
                                {zone.draft && (
                                    <>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            disabled={!canDiscard}
                                            onClick={() =>
                                                open({ kind: 'discard', zone })
                                            }
                                        >
                                            Discard draft
                                        </Button>
                                        <Button
                                            size="sm"
                                            disabled={
                                                deleting &&
                                                !zone.canDeleteAtCutoff
                                            }
                                            onClick={() =>
                                                open({ kind: 'review', zone })
                                            }
                                        >
                                            Review
                                        </Button>
                                    </>
                                )}
                            </div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

function TableList({ branch, editable, open }: ListProps) {
    if (!branch.tables.length)
        return (
            <p className="text-muted-foreground">
                Add a table in Tables before assigning a zone.
            </p>
        );
    return (
        <ul className="divide-y">
            {branch.tables.map((table) => {
                const available = table.appliedAt || table.queuedActive;
                return (
                    <li
                        key={table.id}
                        className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 py-4 wrap-anywhere first:pt-0 last:pb-0"
                    >
                        <div className="min-w-0 space-y-1">
                            <h3 className="font-semibold">{table.name}</h3>
                            <p>
                                {zoneLabel(branch, table.zoneId)} ·{' '}
                                {table.appliedAt
                                    ? availability(table.active)
                                    : available
                                      ? 'Queued table'
                                      : 'Not applied'}
                            </p>
                            {table.queuedZone && (
                                <p className="font-medium text-sky-800 dark:text-sky-300">
                                    Queued →{' '}
                                    {zoneLabel(
                                        branch,
                                        table.queuedZone.id,
                                        true,
                                    )}
                                </p>
                            )}
                            {table.draftZone && (
                                <p className="font-medium">
                                    Draft →{' '}
                                    {zoneLabel(
                                        branch,
                                        table.draftZone.id,
                                        !table.appliedAt,
                                    )}
                                </p>
                            )}
                            {!available ? (
                                <p className="text-muted-foreground">
                                    {branch.initialSetup ? 'Apply' : 'Queue'}{' '}
                                    this table first in Tables.
                                </p>
                            ) : (
                                (table.queuedZone?.valid === false ||
                                    table.draftZone?.valid === false) && (
                                    <p className="text-destructive">
                                        Restore the destination zone or change
                                        this move.
                                    </p>
                                )
                            )}
                        </div>
                        {editable && (
                            <div className="flex flex-wrap gap-2">
                                {(available || table.draftZone) && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            open({ kind: 'move', table })
                                        }
                                    >
                                        {table.draftZone
                                            ? 'Edit draft'
                                            : table.zoneId === null
                                              ? 'Assign zone'
                                              : 'Move table'}
                                    </Button>
                                )}
                                {table.queuedZone && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            open({ kind: 'remove', table })
                                        }
                                    >
                                        Remove from queue
                                    </Button>
                                )}
                                {table.draftZone && (
                                    <Button
                                        size="sm"
                                        disabled={!table.draftZone.valid}
                                        onClick={() =>
                                            open({ kind: 'review', table })
                                        }
                                    >
                                        Review move
                                    </Button>
                                )}
                            </div>
                        )}
                        {table.zoneChangedAt && (
                            <p className="w-full text-xs text-muted-foreground">
                                Moved {table.zoneChangedAt}
                            </p>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

export default function ZonesDialog({
    branch,
    revision,
    editable,
    close,
}: {
    branch: ServiceSetup;
    revision: string;
    editable: boolean;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const [tables, setTables] = useState(false);
    const [action, setAction] = useState<Action>();
    const form = useForm({
        name: '',
        zone: null as number | null,
        queue: false,
    });
    const { data, processing, setData } = form;
    const target: [string, string] = [restaurant, branch.slug];
    const table = action && 'table' in action ? action.table : undefined;
    const zone = action && 'zone' in action ? action.zone : undefined;
    const kind = action?.kind;
    const editing = kind === 'name' || kind === 'delete' || kind === 'move';
    const deleting = kind === 'delete' || zone?.draft?.name === null;
    const destination = branch.zones.find((item) => item.id === data.zone);
    const laterOnly = table
        ? !table.appliedAt || destination?.name === null
        : deleting && !zone?.canDeleteNow;
    const queue = laterOnly || data.queue;
    const queued = table?.queuedZone
        ? zoneLabel(branch, table.queuedZone.id, true)
        : zone?.queued
          ? (zone.queued.name ?? 'Delete zone')
          : null;
    const draft = table?.draftZone
        ? zoneLabel(branch, table.draftZone.id, queue)
        : zone?.draft
          ? (zone.draft.name ?? 'Delete zone')
          : null;
    const discard = kind === 'discard';
    const remove = kind === 'remove';
    const blockedDelete = kind === 'delete' && !zone?.canDeleteAtCutoff;
    const value = table ? data.zone : data.name.trim();
    const currentValue = table ? table.zoneId : zone?.name;
    const queuedValue = table ? table.queuedZone?.id : zone?.queued?.name;
    const draftValue = table ? table.draftZone?.id : zone?.draft?.name;
    const matchesExisting = value === currentValue || value === queuedValue;
    const unchanged =
        (kind === 'name' || kind === 'move') &&
        (value === '' ||
            value === draftValue ||
            (draftValue === undefined && matchesExisting));
    const destinations = branch.zones.filter(
        (item) =>
            item.id === table?.zoneId ||
            ((item.name || item.queued?.name) && item.queued?.name !== null),
    );

    function draftHint() {
        if (blockedDelete)
            return 'Move all tables out in the Tables tab first. Clear any draft or queued moves into this zone, too.';
        if (kind === 'move' && !destinations.length && !table?.draftZone)
            return 'Apply or queue a zone first in the Zones tab.';
        if (kind !== 'delete' && matchesExisting && !unchanged)
            return 'Saving clears the draft. Current and queued settings won’t change.';
        if (value === queuedValue)
            return 'To apply this change now, remove it from the queue and review the draft.';
        if (laterOnly)
            return 'Next resource cutoff only. This change depends on other queued changes.';
        return branch.initialSetup
            ? 'Save a draft, then review and apply it before activation.'
            : 'Save a draft, then review it to apply now or queue for the next resource cutoff.';
    }

    function open(next: Action) {
        if (next.kind === 'name')
            setData(
                'name',
                next.zone?.draft?.name ??
                    next.zone?.name ??
                    next.zone?.queued?.name ??
                    '',
            );
        if ('table' in next)
            setData(
                'zone',
                next.table.draftZone
                    ? next.table.draftZone.id
                    : next.table.zoneId,
            );
        setAction(next);
    }

    function reset() {
        form.resetAndClearErrors();
        setAction(undefined);
    }

    function submit() {
        if (!action || !editable || processing || blockedDelete || unchanged)
            return;
        const done = { ...options, onSuccess: reset };
        if (action.kind === 'name' || action.kind === 'delete') {
            form.transform(() => ({
                revision,
                zone: zone?.id,
                ...(deleting ? { delete: true } : { name: data.name }),
            }));
            return form.submit(zoneDraft(target), done);
        }
        if (action.kind === 'move') {
            form.transform(() => ({ revision, zone: data.zone }));
            return form.submit(
                tableZoneDraft([...target, action.table.id]),
                done,
            );
        }
        form.transform(() => ({
            revision,
            confirmed: true,
            timing: queue ? 'cutoff' : 'now',
        }));
        if ('table' in action) {
            const route = remove ? unqueueTableZone : confirmTableZone;
            return form.submit(route([...target, action.table.id]), done);
        }
        const route = discard
            ? discardZoneDraft
            : remove
              ? unqueueZone
              : confirmZone;
        form.submit(route([...target, action.zone.id]), done);
    }

    const titles = {
        name: zone ? 'Edit zone' : 'Add zone',
        delete: 'Delete zone',
        move: 'Assign table to zone',
        remove: 'Remove from queue?',
        discard: 'Discard zone draft?',
        review: table
            ? 'Review table move'
            : deleting
              ? 'Review zone deletion'
              : 'Review zone',
    };
    const [label, pending] = remove
        ? ['Remove from queue', 'Removing']
        : discard
          ? ['Discard draft', 'Discarding']
          : queue
            ? [queued ? 'Replace queued change' : 'Queue change', 'Queueing']
            : deleting
              ? ['Delete zone now', 'Deleting']
              : ['Apply now', 'Applying'];

    return (
        <ResourceDialog
            branch={branch}
            title={kind ? titles[kind] : 'Physical zones'}
            editable={editable}
            close={close}
            cancel={action ? reset : undefined}
            submission={form}
            add={
                !tables
                    ? { label: 'Add zone', open: () => open({ kind: 'name' }) }
                    : undefined
            }
            action={
                editing
                    ? !blockedDelete && (
                          <SaveButton
                              draft
                              form="zone-draft"
                              data-test="zone-draft-save"
                              processing={processing}
                              disabled={unchanged}
                          />
                      )
                    : action && (
                          <PendingActionButton
                              processing={processing}
                              pendingLabel={pending}
                              status={`${pending} physical zone change`}
                              onClick={submit}
                              variant={
                                  discard || (deleting && !remove && !queue)
                                      ? 'destructive'
                                      : 'default'
                              }
                          >
                              {label}
                          </PendingActionButton>
                      )
            }
        >
            {!action ? (
                <>
                    <nav
                        aria-label="Organize tables"
                        className="flex gap-1 rounded-lg bg-muted p-1"
                    >
                        <Button
                            variant={tables ? 'ghost' : 'outline'}
                            className="flex-1"
                            aria-pressed={!tables}
                            onClick={() => setTables(false)}
                        >
                            <LayoutGrid /> Zones
                        </Button>
                        <Button
                            variant={tables ? 'outline' : 'ghost'}
                            className="flex-1"
                            aria-pressed={tables}
                            onClick={() => setTables(true)}
                        >
                            <Armchair /> Tables
                        </Button>
                    </nav>
                    {tables ? (
                        <TableList
                            branch={branch}
                            editable={editable}
                            open={open}
                        />
                    ) : (
                        <ZoneList
                            branch={branch}
                            editable={editable}
                            open={open}
                        />
                    )}
                </>
            ) : (
                <>
                    {(table || zone) && (
                        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-lg border bg-muted/40 p-4 wrap-anywhere">
                            {table && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Table
                                    </dt>
                                    <dd className="font-medium">
                                        {table.name}
                                    </dd>
                                </>
                            )}
                            <dt className="text-muted-foreground">Current</dt>
                            <dd>
                                {table
                                    ? zoneLabel(branch, table.zoneId)
                                    : (zone?.name ?? 'Not applied')}
                            </dd>
                            {zone && deleting && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Tables
                                    </dt>
                                    <dd>
                                        {branch.tables
                                            .filter(
                                                (row) => row.zoneId === zone.id,
                                            )
                                            .map((row) => row.name)
                                            .join(' · ') || 'None'}
                                    </dd>
                                </>
                            )}
                            {queued && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Queued
                                    </dt>
                                    <dd>{queued}</dd>
                                </>
                            )}
                            {!editing && draft && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Draft
                                    </dt>
                                    <dd className="font-semibold">{draft}</dd>
                                </>
                            )}
                        </dl>
                    )}
                    {editing ? (
                        <form
                            id="zone-draft"
                            className="space-y-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                submit();
                            }}
                        >
                            {kind === 'name' && (
                                <div className="grid gap-2">
                                    <Label htmlFor="zone-name">Zone name</Label>
                                    <Input
                                        id="zone-name"
                                        autoFocus
                                        required
                                        maxLength={255}
                                        placeholder="Patio"
                                        value={data.name}
                                        readOnly={processing}
                                        aria-invalid={!!form.errors.name}
                                        onChange={(event) => {
                                            form.clearErrors('name');
                                            setData('name', event.target.value);
                                        }}
                                    />
                                    <InputError message={form.errors.name} />
                                </div>
                            )}
                            {kind === 'move' && table && (
                                <fieldset
                                    disabled={processing}
                                    className="grid gap-2"
                                >
                                    <legend className="mb-2 font-medium">
                                        Destination
                                    </legend>
                                    {[null, ...destinations].map((item) => (
                                        <label
                                            key={item?.id ?? 'none'}
                                            className="flex cursor-pointer items-center gap-3 rounded-lg border p-3 wrap-anywhere hover:bg-muted/40 has-checked:border-primary has-checked:bg-muted/50"
                                        >
                                            <input
                                                type="radio"
                                                name="zone"
                                                className="size-4 shrink-0 accent-primary"
                                                checked={
                                                    data.zone ===
                                                    (item?.id ?? null)
                                                }
                                                disabled={
                                                    !table.appliedAt &&
                                                    !table.queuedActive &&
                                                    !!item
                                                }
                                                onChange={() =>
                                                    setData(
                                                        'zone',
                                                        item?.id ?? null,
                                                    )
                                                }
                                            />
                                            {item
                                                ? (item.name ??
                                                  `${item.queued?.name} · Next cutoff only`)
                                                : 'No zone'}
                                            {item?.name &&
                                                item.queued?.name &&
                                                ` → ${item.queued.name} at cutoff`}
                                        </label>
                                    ))}
                                    <InputError message={form.errors.zone} />
                                </fieldset>
                            )}
                            <p className="text-muted-foreground">
                                {draftHint()}
                            </p>
                        </form>
                    ) : remove ? (
                        <>
                            <p>
                                Current settings won’t change.{' '}
                                {draft
                                    ? 'Your newer draft will stay in place.'
                                    : 'The queued change will return to drafts.'}
                            </p>
                            {((zone &&
                                !zone.name &&
                                branch.tables.some(
                                    (row) => row.queuedZone?.id === zone.id,
                                )) ||
                                (table &&
                                    branch.zones.some(
                                        (item) =>
                                            item.id === table.zoneId &&
                                            item.queued?.name === null,
                                    ))) && (
                                <p className="text-amber-800 dark:text-amber-300">
                                    This will block the cutoff until you resolve
                                    the dependent changes.
                                </p>
                            )}
                        </>
                    ) : discard ? (
                        <p>
                            Only this draft will be removed. Current and queued
                            settings won’t change.
                        </p>
                    ) : (
                        <>
                            {!branch.initialSetup && !laterOnly && (
                                <ChangeTiming
                                    legend="When should this take effect?"
                                    queue={queue}
                                    disabled={processing}
                                    onChange={(later) =>
                                        setData('queue', later)
                                    }
                                />
                            )}
                            {laterOnly && (
                                <p className="font-medium">
                                    Next resource cutoff only.{' '}
                                    {deleting
                                        ? 'All remaining tables must move out first.'
                                        : 'The table or zone is queued for creation.'}
                                </p>
                            )}
                            <p>
                                {queue
                                    ? 'Queue only. Nothing changes until you confirm the next resource cutoff.'
                                    : 'Takes effect when you confirm now. Table availability stays the same.'}
                            </p>
                            {queued && (
                                <p className="text-amber-800 dark:text-amber-300">
                                    {queue
                                        ? 'This replaces the queued change.'
                                        : 'The queued change will still take effect at the next cutoff.'}
                                </p>
                            )}
                        </>
                    )}
                </>
            )}
        </ResourceDialog>
    );
}
