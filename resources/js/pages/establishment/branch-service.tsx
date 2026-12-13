import { Link, useForm, usePage } from '@inertiajs/react';
import {
    Armchair,
    ChefHat,
    CircleAlert,
    CircleCheck,
    CirclePause,
    LayoutGrid,
    ListTree,
    ShoppingBag,
    Utensils,
} from 'lucide-react';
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
import { cn } from '@/lib/utils';
import { activate, modes, suspend } from '@/routes/establishment';
import { index as products } from '@/routes/products';
import AreaAssignmentsDialog from './area-assignments-dialog';
import ProfileDialog, { useProfileSubmission } from './profile-dialog';
import {
    type AreaAssignment,
    hasQueuedTableChange,
    type PhysicalZone,
    type WorkArea,
} from './resource-dialog';
import TablesDialog, { type DiningTable } from './tables-dialog';
import WorkAreasDialog from './work-areas-dialog';
import ZonesDialog from './zones-dialog';

export type ServiceSetup = {
    name: string;
    slug: string;
    state: 'pending' | 'active' | 'suspended';
    initialSetup: boolean;
    tableService: boolean;
    takeaway: boolean;
    periodStartedAt: string | null;
    cutoffRevision: string | null;
    tables: DiningTable[];
    zones: PhysicalZone[];
    workAreas: WorkArea[];
    areaAssignments: AreaAssignment[];
    blockers: string[];
    activationRevision: string | null;
    suspensionRevision: string | null;
    serviceRoster: { id: number; name: string; owner: boolean }[] | null;
};

function hasTableDraft(table: DiningTable) {
    return (
        table.draftActive !== null ||
        table.draftName !== null ||
        !!table.draftCapacity ||
        !!table.draftZone
    );
}

export default function BranchService({
    branch,
    revision,
}: {
    branch: ServiceSetup;
    revision: string;
}) {
    const { currentTeam, dashboard } = usePage().props;
    const [dialog, setDialog] = useState<
        'modes' | 'tables' | 'zones' | 'areas' | 'assignments' | 'availability'
    >();
    const close = () => setDialog(undefined);
    const editable = branch.initialSetup && !dashboard!.readOnly;
    const canEditResources =
        editable || (!!branch.periodStartedAt && !dashboard!.readOnly);
    const activeAreas = branch.workAreas.filter(
        (area) => area.effective?.active,
    ).length;
    const queuedAreas = branch.workAreas.filter((area) => area.queued).length;
    const assigned = branch.areaAssignments.filter(
        (item) => item.areaId !== null,
    ).length;
    const queuedAssignments = branch.areaAssignments.filter(
        (item) => item.queued,
    ).length;
    const queued = branch.tables.filter(hasQueuedTableChange).length;
    const zones = branch.zones.filter((zone) => zone.name !== null).length;
    const queuedZones = branch.zones.filter((zone) => zone.queued).length;
    const selected = [
        branch.tableService && 'Table service',
        branch.takeaway && 'Takeaway',
    ]
        .filter(Boolean)
        .join(' + ');
    const active = branch.tables.filter(
        (table) => table.appliedAt && table.active,
    ).length;
    const suspended = branch.state === 'suspended';
    const live = branch.state === 'active';
    const { blockers } = branch;

    return (
        <div className="w-full space-y-3 border-t pt-3 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p className="font-medium">
                        {selected ||
                            (editable
                                ? 'Select at least one service mode.'
                                : 'No service modes selected')}
                    </p>
                    {(branch.tableService || branch.tables.length > 0) && (
                        <p className="mt-1 text-muted-foreground">
                            {active} active {active === 1 ? 'table' : 'tables'}
                            {branch.tables.some(hasTableDraft) &&
                                ' · Unapplied drafts'}
                            {queued > 0 && ` · ${queued} queued`}
                        </p>
                    )}
                    {branch.zones.length > 0 && (
                        <p className="mt-1 text-muted-foreground">
                            {zones} physical {zones === 1 ? 'zone' : 'zones'}
                            {branch.zones.some((zone) => zone.draft) &&
                                ' · Unapplied drafts'}
                            {queuedZones > 0 && ` · ${queuedZones} queued`}
                        </p>
                    )}
                    {branch.workAreas.length > 0 && (
                        <p className="mt-1 text-muted-foreground">
                            {activeAreas} active work{' '}
                            {activeAreas === 1 ? 'area' : 'areas'}
                            {branch.workAreas.some((area) => area.draft) &&
                                ' · Unapplied drafts'}
                            {queuedAreas > 0 && ` · ${queuedAreas} queued`}
                        </p>
                    )}
                    {(assigned > 0 ||
                        queuedAssignments > 0 ||
                        branch.areaAssignments.some((item) => item.draft)) && (
                        <p className="mt-1 text-muted-foreground">
                            {assigned} {assigned === 1 ? 'product' : 'products'}{' '}
                            assigned
                            {branch.areaAssignments.some(
                                (item) => item.draft,
                            ) && ' · Unapplied drafts'}
                            {queuedAssignments > 0 &&
                                ` · ${queuedAssignments} queued`}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap gap-2">
                    {editable && (
                        <Button
                            size="sm"
                            variant="outline"
                            aria-label={`Service modes for ${branch.slug}`}
                            onClick={() => setDialog('modes')}
                        >
                            <Utensils /> Service modes
                        </Button>
                    )}
                    {(canEditResources || branch.tables.length > 0) && (
                        <Button
                            size="sm"
                            variant="outline"
                            aria-label={`Tables for ${branch.slug}`}
                            onClick={() => setDialog('tables')}
                        >
                            <Armchair /> Tables
                        </Button>
                    )}
                    {(canEditResources || branch.zones.length > 0) && (
                        <Button
                            size="sm"
                            variant="outline"
                            aria-label={`Physical zones for ${branch.slug}`}
                            onClick={() => setDialog('zones')}
                        >
                            <LayoutGrid /> Physical zones
                        </Button>
                    )}
                    {(canEditResources || branch.workAreas.length > 0) && (
                        <Button
                            size="sm"
                            variant="outline"
                            aria-label={`Work areas for ${branch.slug}`}
                            onClick={() => setDialog('areas')}
                        >
                            <ChefHat /> Work areas
                        </Button>
                    )}
                    {(canEditResources ||
                        branch.areaAssignments.length > 0) && (
                        <Button
                            size="sm"
                            variant="outline"
                            aria-label={`Product assignments for ${branch.slug}`}
                            onClick={() => setDialog('assignments')}
                        >
                            <ListTree /> Product assignments
                        </Button>
                    )}
                </div>
            </div>
            {!dashboard!.readOnly &&
                blockers.some(
                    (item) => live || (item !== 'profile' && item !== 'modes'),
                ) && (
                    <div
                        role="status"
                        className={cn(
                            'space-y-1 rounded-lg px-4 py-3',
                            live
                                ? 'bg-amber-50 text-amber-950 dark:bg-amber-950/50 dark:text-amber-100'
                                : 'bg-muted/60',
                        )}
                    >
                        <p className="flex items-center gap-2 font-medium">
                            {live && <CircleAlert className="size-4" />}
                            {live
                                ? 'Needs attention'
                                : suspended
                                  ? 'Before reactivation'
                                  : 'Before activation'}
                        </p>
                        {live && blockers.includes('profile') && (
                            <p>Complete the missing profile details above.</p>
                        )}
                        {blockers.includes('table') && (
                            <p>
                                {editable
                                    ? 'Apply at least one active table in this branch, or choose Takeaway only.'
                                    : 'Table service needs an active table. In Tables, queue a table for activation and confirm the resource cutoff.'}
                            </p>
                        )}
                        {blockers.includes('menu') && (
                            <p>
                                {live && 'The public menu is empty. '}
                                Publish a priced item in{' '}
                                <Link
                                    className="font-medium underline underline-offset-2"
                                    href={products(currentTeam!.slug)}
                                >
                                    Products
                                </Link>
                                .
                            </p>
                        )}
                        {blockers.includes('staff') && (
                            <p>This branch needs an active administrator.</p>
                        )}
                        {live && (
                            <p>
                                This branch stays active. Resolve these issues
                                before any future reactivation.
                            </p>
                        )}
                    </div>
                )}
            {branch.serviceRoster && !branch.activationRevision && (
                <details className="space-y-2 border-t pt-3">
                    <summary className="cursor-pointer font-medium">
                        Service access after activation (
                        {branch.serviceRoster.length})
                    </summary>
                    <ServiceRoster employees={branch.serviceRoster} />
                </details>
            )}
            {branch.suspensionRevision && (
                <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-3">
                    <p className="flex items-center gap-2 font-medium">
                        <CircleCheck className="size-4 text-emerald-600" />
                        Service available
                    </p>
                    <Button
                        size="sm"
                        variant="outline"
                        aria-label={`Suspend branch /${branch.slug}`}
                        onClick={() => setDialog('availability')}
                    >
                        <CirclePause /> Suspend branch
                    </Button>
                </div>
            )}
            {suspended && !dashboard!.readOnly && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-amber-50 px-4 py-3 text-amber-950 dark:bg-amber-950/50 dark:text-amber-100">
                    <div className="flex items-start gap-2">
                        <CirclePause className="mt-0.5 size-4 shrink-0" />
                        <div>
                            <p className="font-medium">Service suspended</p>
                            <p>
                                Customers see a temporary notice instead of the
                                menu.
                            </p>
                        </div>
                    </div>
                    {branch.activationRevision && (
                        <Button
                            size="sm"
                            onClick={() => setDialog('availability')}
                        >
                            Review reactivation
                        </Button>
                    )}
                </div>
            )}
            {branch.activationRevision && !suspended && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-emerald-50 px-4 py-3 dark:bg-emerald-950/50">
                    <span className="flex items-center gap-2 font-medium text-emerald-800 dark:text-emerald-300">
                        <CircleCheck className="size-4" /> All requirements met
                    </span>
                    <Button size="sm" onClick={() => setDialog('availability')}>
                        Review activation
                    </Button>
                </div>
            )}
            {dialog === 'modes' && editable && (
                <ModesDialog
                    branch={branch}
                    revision={revision}
                    close={close}
                />
            )}
            {dialog === 'tables' && (
                <TablesDialog
                    branch={branch}
                    revision={revision}
                    editable={canEditResources}
                    close={close}
                />
            )}
            {dialog === 'zones' && (
                <ZonesDialog
                    branch={branch}
                    revision={revision}
                    editable={canEditResources}
                    close={close}
                />
            )}
            {dialog === 'areas' && (
                <WorkAreasDialog
                    branch={branch}
                    revision={revision}
                    editable={canEditResources}
                    close={close}
                />
            )}
            {dialog === 'assignments' && (
                <AreaAssignmentsDialog
                    branch={branch}
                    revision={revision}
                    editable={canEditResources}
                    close={close}
                />
            )}
            {dialog === 'availability' &&
                (branch.activationRevision || branch.suspensionRevision) && (
                    <AvailabilityDialog
                        branch={branch}
                        selected={selected}
                        close={close}
                    />
                )}
        </div>
    );
}

function ModesDialog({
    branch,
    revision,
    close,
}: {
    branch: ServiceSetup;
    revision: string;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const form = useForm({
        revision,
        table_service: branch.tableService,
        takeaway: branch.takeaway,
    });
    return (
        <ProfileDialog
            title="Service modes"
            description={`Choose one or both for ${branch.name} /${branch.slug}. Saving won’t activate the branch.`}
            close={close}
            processing={form.processing}
            dirty={form.isDirty}
            submit={() =>
                form.submit(modes([restaurant, branch.slug]), options)
            }
        >
            {(
                [
                    [
                        'table_service',
                        'Table service',
                        'Requires at least one active table applied here.',
                        Utensils,
                    ],
                    [
                        'takeaway',
                        'Takeaway',
                        'No tables or pickup station required.',
                        ShoppingBag,
                    ],
                ] as const
            ).map(([key, title, hint, Icon]) => (
                <label
                    key={key}
                    className="flex items-start gap-3 rounded-lg border p-4 has-checked:border-primary has-checked:bg-muted/40"
                >
                    <Icon className="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                    <span className="flex-1 text-sm">
                        <span className="block font-medium">{title}</span>
                        <span className="mt-1 block text-muted-foreground">
                            {hint}
                        </span>
                    </span>
                    <input
                        type="checkbox"
                        aria-label={title}
                        className="mt-0.5 size-5 shrink-0 accent-primary"
                        disabled={form.processing}
                        checked={form.data[key]}
                        onChange={(event) =>
                            form.setData(key, event.target.checked)
                        }
                    />
                </label>
            ))}
        </ProfileDialog>
    );
}

function ServiceRoster({
    employees,
}: {
    employees: NonNullable<ServiceSetup['serviceRoster']>;
}) {
    return (
        <ul className="divide-y rounded-lg border px-3 text-sm">
            {employees.map((employee) => (
                <li
                    key={employee.id}
                    className="flex flex-wrap items-center justify-between gap-x-3 py-2"
                >
                    <span className="font-medium wrap-anywhere">
                        {employee.name}
                    </span>
                    <span className="text-muted-foreground">
                        {employee.owner ? 'Owner' : `Employee #${employee.id}`}
                    </span>
                </li>
            ))}
        </ul>
    );
}

function AvailabilityDialog({
    branch,
    selected,
    close,
}: {
    branch: ServiceSetup;
    selected: string;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const form = useForm({
        revision: branch.suspensionRevision ?? branch.activationRevision,
        confirmed: true,
        access_reviewed: false,
    });
    const suspending = branch.state === 'active';
    const initial = branch.state === 'pending';
    const { action, pending, transition, note } = {
        pending: {
            action: 'Activate branch',
            pending: 'Activating',
            transition: 'Setup pending → Active',
            note: 'You won’t be able to change service modes after activation.',
        },
        active: {
            action: 'Suspend branch',
            pending: 'Suspending',
            transition: 'Active → Suspended',
            note: 'PINs and device authorizations won’t change. You can reactivate this branch once it meets all requirements.',
        },
        suspended: {
            action: 'Reactivate branch',
            pending: 'Reactivating',
            transition: 'Suspended → Active',
            note: 'Staff must unlock terminals again. The current resource period continues and queued changes stay pending.',
        },
    }[branch.state];
    const submit = suspending ? suspend : activate;
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !form.processing) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 overflow-y-auto">
                <DialogHeader className="text-left">
                    <DialogTitle>{action}?</DialogTitle>
                    <DialogDescription>
                        {suspending
                            ? 'Staff will lose Service access here and terminals will lock. Customers will see a temporary notice instead of the menu.'
                            : 'Customers will see the published menu and authorized staff can enter Service.'}
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-1 rounded-lg border bg-muted/40 p-4 text-sm">
                    <p className="font-semibold wrap-anywhere">
                        {branch.name} /{branch.slug}
                    </p>
                    <p>{selected}</p>
                    <p className="pt-2 text-muted-foreground">{transition}</p>
                </div>
                {branch.serviceRoster && (
                    <section className="space-y-2 text-sm">
                        <h3 className="font-semibold">
                            Service access after activation (
                            {branch.serviceRoster.length})
                        </h3>
                        <ServiceRoster employees={branch.serviceRoster} />
                        <label className="flex items-start gap-2 pt-1 font-medium">
                            <input
                                type="checkbox"
                                className="mt-0.5 size-4 shrink-0 accent-primary"
                                checked={form.data.access_reviewed}
                                disabled={form.processing}
                                onChange={(event) =>
                                    form.setData(
                                        'access_reviewed',
                                        event.target.checked,
                                    )
                                }
                            />
                            I reviewed who can enter Service at this branch.
                        </label>
                    </section>
                )}
                <p className="text-sm text-muted-foreground">
                    {note}
                    {initial &&
                        branch.tables.some(hasTableDraft) &&
                        ' Table drafts will stay unapplied.'}
                    {initial &&
                        branch.zones.some((zone) => zone.draft) &&
                        ' Zone drafts will stay unapplied.'}
                    {initial &&
                        branch.workAreas.some((area) => area.draft) &&
                        ' Work area drafts will stay unapplied.'}
                    {initial &&
                        branch.areaAssignments.some((item) => item.draft) &&
                        ' Assignment drafts will stay unapplied.'}
                </p>
                <DialogFooter>
                    <Button
                        variant="outline"
                        disabled={form.processing}
                        onClick={close}
                    >
                        Cancel
                    </Button>
                    <PendingActionButton
                        variant={suspending ? 'destructive' : 'default'}
                        disabled={
                            !!branch.serviceRoster && !form.data.access_reviewed
                        }
                        processing={form.processing}
                        pendingLabel={pending}
                        status={`${pending} branch`}
                        onClick={() =>
                            form.submit(
                                submit([restaurant, branch.slug]),
                                options,
                            )
                        }
                    >
                        {action}
                    </PendingActionButton>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
