import { useForm, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { resourceCutoff } from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';
import type { DiningTable } from './tables-dialog';

export type AreaSettings = { name: string; active: boolean };

export type PhysicalZone = {
    id: number;
    name: string | null;
    draft: { name: string | null } | null;
    queued: { name: string | null } | null;
    canDeleteNow: boolean;
    canDeleteAtCutoff: boolean;
    appliedAt: string | null;
};

export function zoneLabel(
    branch: ServiceSetup,
    id: number | null,
    next = false,
) {
    if (id === null) return 'No zone';
    const zone = branch.zones.find((item) => item.id === id)!;
    return (
        (next ? zone.queued?.name : null) ??
        zone.name ??
        zone.queued?.name ??
        `Zone #${id} · Not applied`
    );
}

function blockedDeletion(zone: PhysicalZone) {
    return zone.queued?.name === null && !zone.canDeleteAtCutoff;
}

type AssignmentChange = { areaId: number | null; valid: boolean };

export type AreaAssignment = {
    id: number;
    productId: number;
    productName: string;
    areaId: number | null;
    draft: AssignmentChange | null;
    queued: AssignmentChange | null;
    appliedAt: string | null;
    revision: string;
};

export type WorkArea = {
    id: number;
    effective: AreaSettings | null;
    draft: AreaSettings | null;
    queued: AreaSettings | null;
    appliedAt: string | null;
    revision: string;
};

export function availability(active: boolean) {
    return active ? 'Active' : 'Inactive';
}

export function capacityLabel(people: number | null) {
    if (people === null) return 'Not set';
    return people === 1 ? '1 person' : `${people} people`;
}

export function hasQueuedTableChange(table: DiningTable) {
    return (
        table.queuedActive !== null ||
        table.queuedName !== null ||
        !!table.queuedCapacity ||
        !!table.queuedZone
    );
}

export function ChangeTiming({
    legend,
    disabled,
    queue,
    onChange,
}: {
    legend: string;
    disabled: boolean;
    queue: boolean;
    onChange: (queue: boolean) => void;
}) {
    return (
        <fieldset disabled={disabled} className="grid gap-2 sm:grid-cols-2">
            <legend className="mb-2 font-medium">{legend}</legend>
            {[false, true].map((later) => (
                <label
                    key={String(later)}
                    className="flex cursor-pointer items-center gap-3 rounded-lg border p-3 hover:bg-muted/40 has-checked:border-primary has-checked:bg-muted/50"
                >
                    <input
                        type="radio"
                        name="timing"
                        className="size-4 shrink-0 accent-primary"
                        checked={queue === later}
                        onChange={() => onChange(later)}
                    />
                    {later ? 'At the next cutoff' : 'Now'}
                </label>
            ))}
        </fieldset>
    );
}

export function areaLabel(settings: AreaSettings | null) {
    return settings
        ? `${settings.name} · ${availability(settings.active)}`
        : 'Not applied';
}

export function assignmentLabel(
    branch: ServiceSetup,
    id: number | null,
    next = false,
) {
    if (id === null) return 'Unassigned';
    const area = branch.workAreas.find((item) => item.id === id)!;
    const settings = next ? (area.queued ?? area.effective) : area.effective;
    if (!settings) return `Area #${id} · Not applied`;
    return `${settings.name} #${id}${settings.active ? '' : ' · Inactive'}`;
}

export function AreaImpact({
    branch,
    areaId,
}: {
    branch: ServiceSetup;
    areaId: number;
}) {
    const retained = branch.areaAssignments.filter(
        (item) => item.areaId === areaId && !item.queued,
    ).length;
    if (!retained) return null;
    return (
        <p className="text-amber-800 dark:text-amber-300">
            {retained}{' '}
            {retained === 1
                ? 'product will stay assigned'
                : 'products will stay assigned'}{' '}
            to this inactive area.
        </p>
    );
}

function CutoffReview({ branch }: { branch: ServiceSetup }) {
    const tables = branch.tables.filter(hasQueuedTableChange);
    const zones = branch.zones.filter((zone) => zone.queued);
    const areas = branch.workAreas.filter((area) => area.queued);
    const assignments = branch.areaAssignments.filter((item) => item.queued);
    const losesTableService =
        branch.tableService &&
        branch.tables.some((table) => table.appliedAt && table.active) &&
        !branch.tables.some(
            (table) => table.queuedActive ?? (table.appliedAt && table.active),
        );

    return (
        <>
            <p>
                Confirming ends the current resource period and applies all
                changes below together. Drafts stay separate.
            </p>
            <ul className="divide-y rounded-lg border bg-muted/40 px-4 wrap-anywhere">
                {tables.map((table) => (
                    <li
                        key={`table-${table.id}`}
                        className="flex flex-wrap justify-between gap-2 py-3"
                    >
                        <span className="font-medium">
                            Table · {table.name}
                            {table.queuedName && ` → ${table.queuedName}`}
                        </span>
                        {table.queuedActive !== null && (
                            <span className="text-muted-foreground">
                                {table.appliedAt
                                    ? availability(table.active)
                                    : 'Not applied'}{' '}
                                → {availability(table.queuedActive)}
                            </span>
                        )}
                        {table.queuedCapacity && (
                            <p className="w-full">
                                Capacity:{' '}
                                {table.appliedAt &&
                                    `${capacityLabel(table.capacity)} → `}
                                {capacityLabel(table.queuedCapacity.people)}
                            </p>
                        )}
                        {table.queuedZone && (
                            <div className="w-full">
                                Zone: {zoneLabel(branch, table.zoneId)} →{' '}
                                {zoneLabel(branch, table.queuedZone.id, true)}
                                {!table.queuedZone.valid && (
                                    <p
                                        role="alert"
                                        className="text-destructive"
                                    >
                                        Cannot apply. Queue the missing table or
                                        zone, or remove this move.
                                    </p>
                                )}
                            </div>
                        )}
                    </li>
                ))}
                {zones.map((zone) => (
                    <li key={`zone-${zone.id}`} className="space-y-1 py-3">
                        <p className="font-medium">
                            Physical zone · {zone.name ?? 'Not applied'} →{' '}
                            {zone.queued!.name ?? 'Delete zone'}
                        </p>
                        {blockedDeletion(zone) && (
                            <p role="alert" className="text-destructive">
                                Cannot delete this zone. Move all tables out or
                                remove the queued deletion.
                            </p>
                        )}
                    </li>
                ))}
                {areas.map((area) => (
                    <li key={area.id} className="space-y-1 py-3">
                        <p className="font-medium">Work area #{area.id}</p>
                        <p>
                            {areaLabel(area.effective)} →{' '}
                            {areaLabel(area.queued)}
                        </p>
                        {!area.queued!.active && (
                            <AreaImpact branch={branch} areaId={area.id} />
                        )}
                    </li>
                ))}
                {assignments.map((item) => (
                    <li
                        key={`assignment-${item.id}`}
                        className="space-y-1 py-3"
                    >
                        <p className="font-medium">
                            Product · {item.productName} #{item.productId}
                        </p>
                        <p>
                            {assignmentLabel(branch, item.areaId)} →{' '}
                            {assignmentLabel(branch, item.queued!.areaId, true)}
                        </p>
                        {!item.queued!.valid && (
                            <p role="alert" className="text-destructive">
                                Cannot apply. Queue an active work area or
                                change this product’s queued assignment.
                            </p>
                        )}
                    </li>
                ))}
            </ul>
            {losesTableService && (
                <p className="rounded-lg bg-amber-50 p-3 text-amber-950 dark:bg-amber-950/50 dark:text-amber-100">
                    Table service will have no active tables. The branch stays{' '}
                    {branch.state}, but reactivation will require an active
                    table.
                </p>
            )}
        </>
    );
}

export default function ResourceDialog({
    branch,
    title,
    editable,
    close,
    cancel,
    submission,
    add,
    action,
    children,
}: {
    branch: ServiceSetup;
    title: string;
    editable: boolean;
    close: () => void;
    cancel?: () => void;
    submission: { processing: boolean; wasSuccessful: boolean };
    add?: { label: string; open: () => void };
    action?: ReactNode;
    children: ReactNode;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const [review, setReview] = useState<ServiceSetup>();
    const form = useForm({});
    const busy = submission.processing || form.processing;
    const result = usePage().flash.resourceResult;
    const listing = !review && !cancel;
    const tables = branch.tables.filter(hasQueuedTableChange).length;
    const zones = branch.zones.filter((zone) => zone.queued).length;
    const areas = branch.workAreas.filter((area) => area.queued).length;
    const assignments = branch.areaAssignments.filter(
        (item) => item.queued,
    ).length;
    const count = tables + zones + areas + assignments;
    const blocked =
        review?.areaAssignments.some((item) => item.queued?.valid === false) ||
        review?.tables.some((table) => table.queuedZone?.valid === false) ||
        review?.zones.some(blockedDeletion);
    const heading = review ? 'Review resource cutoff' : title;

    function apply() {
        if (!review || busy || !editable || blocked) return;
        form.transform(() => ({
            revision: review.cutoffRevision,
            confirmed: true,
        }));
        form.submit(resourceCutoff([restaurant, review.slug]), {
            ...options,
            onSuccess: () => setReview(undefined),
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 grid-rows-[auto_minmax(0,1fr)_auto] gap-0 overflow-hidden p-0 sm:max-w-xl">
                <DialogHeader className="max-h-[32dvh] overflow-y-auto p-5 text-left">
                    <DialogTitle className="pr-6" aria-live="polite">
                        {heading}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {branch.name} /{branch.slug}
                    </DialogDescription>
                    {listing &&
                        (submission.wasSuccessful || form.wasSuccessful) &&
                        typeof result === 'string' && (
                            <p
                                role="status"
                                className="text-sm font-medium wrap-anywhere text-emerald-800 dark:text-emerald-300"
                            >
                                {result}
                            </p>
                        )}
                </DialogHeader>
                <div
                    key={heading}
                    className="space-y-4 overflow-y-auto overscroll-contain px-5 pb-5 text-sm"
                >
                    {listing && (branch.periodStartedAt || add) && (
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            {branch.periodStartedAt && (
                                <div className="text-muted-foreground">
                                    <p className="font-medium text-foreground">
                                        Current period started
                                    </p>
                                    {branch.periodStartedAt}
                                </div>
                            )}
                            {editable && add && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={add.open}
                                >
                                    <Plus /> {add.label}
                                </Button>
                            )}
                        </div>
                    )}
                    {listing && count > 0 && (
                        <div className="space-y-1 rounded-lg bg-muted/60 p-3 text-muted-foreground">
                            <p className="font-medium text-foreground">
                                {[
                                    tables &&
                                        `${tables} ${tables === 1 ? 'table' : 'tables'}`,
                                    zones &&
                                        `${zones} ${zones === 1 ? 'zone' : 'zones'}`,
                                    areas &&
                                        `${areas} work ${areas === 1 ? 'area' : 'areas'}`,
                                    assignments &&
                                        `${assignments} product ${assignments === 1 ? 'assignment' : 'assignments'}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                            {editable
                                ? 'Queued for the next resource cutoff. Takes effect when the owner confirms Apply next-period changes. No cutoff has been confirmed yet.'
                                : 'These queued changes cannot be applied because the restaurant has withdrawn.'}
                        </div>
                    )}
                    {review ? <CutoffReview branch={review} /> : children}
                </div>
                <DialogFooter className="border-t px-5 py-3">
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={
                            review
                                ? () => setReview(undefined)
                                : (cancel ?? close)
                        }
                    >
                        {listing ? 'Done' : 'Cancel'}
                    </Button>
                    {editable && !review && action}
                    {editable && listing && branch.cutoffRevision && (
                        <Button onClick={() => setReview(branch)}>
                            Review cutoff ({count})
                        </Button>
                    )}
                    {editable && review && (
                        <PendingActionButton
                            processing={form.processing}
                            disabled={blocked}
                            pendingLabel="Applying"
                            status="Applying all queued resource changes"
                            onClick={apply}
                        >
                            Apply next-period changes
                        </PendingActionButton>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
