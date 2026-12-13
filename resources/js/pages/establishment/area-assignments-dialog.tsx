import { useForm, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    applyAreaAssignment,
    areaAssignmentDraft,
    queueAreaAssignment,
    unqueueAreaAssignment,
} from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';
import ResourceDialog, {
    type AreaAssignment,
    assignmentLabel,
} from './resource-dialog';

type Product = { id: number; name: string };
type Selection = { product: Product; assignment?: AreaAssignment };

const actions = {
    apply: {
        title: 'Apply this assignment now?',
        label: 'Apply now',
        pending: 'Applying',
        route: applyAreaAssignment,
    },
    queue: {
        title: 'Queue this assignment?',
        label: 'Queue change',
        pending: 'Queueing',
        route: queueAreaAssignment,
    },
    replace: {
        title: 'Replace the queued assignment?',
        label: 'Replace queued change',
        pending: 'Replacing',
        route: queueAreaAssignment,
    },
    remove: {
        title: 'Remove from queue?',
        label: 'Remove from queue',
        pending: 'Removing',
        route: unqueueAreaAssignment,
    },
};

function intendedArea(item?: AreaAssignment) {
    const change = item?.draft ?? item?.queued;
    return change ? change.areaId : (item?.areaId ?? null);
}

function AssignmentDetails({
    product,
    assignment,
    branch,
}: Selection & { branch: ServiceSetup }) {
    return (
        <div className="min-w-0 space-y-1 wrap-anywhere">
            <h3 className="font-semibold">
                {product.name}{' '}
                <span className="text-xs font-normal text-muted-foreground">
                    #{product.id}
                </span>
            </h3>
            <p className="text-muted-foreground">
                {(assignment?.draft || assignment?.queued) && 'Current: '}
                {assignmentLabel(branch, assignment?.areaId ?? null)}
            </p>
            {assignment?.appliedAt && (
                <p className="text-xs text-muted-foreground">
                    Applied {assignment.appliedAt}
                </p>
            )}
            {assignment?.queued && (
                <p className="font-medium text-sky-800 dark:text-sky-300">
                    Queued →{' '}
                    {assignmentLabel(branch, assignment.queued.areaId, true)}
                </p>
            )}
            {assignment?.draft && (
                <p className="font-medium">
                    Draft →{' '}
                    {assignmentLabel(branch, assignment.draft.areaId, true)}
                </p>
            )}
            {assignment?.queued?.valid === false && (
                <p className="text-destructive">
                    Cutoff blocked. Queue the area as active, or change or
                    remove this assignment from the queue.
                </p>
            )}
            {assignment?.draft?.valid === false && (
                <p className="text-destructive">
                    The draft needs an active work area. Edit it or activate the
                    area first.
                </p>
            )}
        </div>
    );
}

export default function AreaAssignmentsDialog({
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
    const { products } = usePage<{ products: Product[] }>().props;
    const { restaurant, options } = useProfileSubmission(close);
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState<Selection>();
    const [review, setReview] = useState<keyof typeof actions>();
    const form = useForm<{ area: number | null }>({ area: null });
    const { processing, data } = form;
    const item = selected?.assignment;
    const action = review && actions[review];
    const assignments = new Map(
        branch.areaAssignments.map((row) => [row.productId, row]),
    );
    const matches = products.filter((product) =>
        `${product.name} #${product.id}`
            .toLowerCase()
            .includes(query.trim().toLowerCase()),
    );
    const areas = branch.workAreas.filter(
        (area) => (area.queued ?? area.effective)?.active,
    );
    const choices = [null, ...areas.map((area) => area.id)];
    // An inactive area can be kept by clearing the draft, never newly assigned.
    if (item?.draft && !choices.includes(item.areaId))
        choices.push(item.areaId);
    const target = areas.find((area) => area.id === data.area);
    const dependency = !target?.effective?.active && target?.queued;
    const keepCurrent = data.area === (item?.areaId ?? null);
    const clearsDraft =
        item?.draft && (keepCurrent || data.area === item.queued?.areaId);

    function reset() {
        setSelected(undefined);
        setReview(undefined);
        form.resetAndClearErrors();
    }

    function submit() {
        if (!selected || !editable || processing) return;
        const done = { ...options, onSuccess: reset };
        const target: [string, string] = [restaurant, branch.slug];
        if (action && item) {
            form.transform(() => ({
                revision: item.revision,
                confirmed: true,
            }));
            return form.submit(action.route([...target, item.id]), done);
        }
        form.transform(({ area }) => ({
            area,
            product: selected.product.id,
            revision,
        }));
        form.submit(areaAssignmentDraft(target), done);
    }

    return (
        <ResourceDialog
            branch={branch}
            editable={editable}
            close={close}
            cancel={selected ? reset : undefined}
            submission={form}
            title={
                action?.title ??
                (selected ? 'Choose a work area' : 'Product assignments')
            }
            action={
                action ? (
                    <PendingActionButton
                        processing={processing}
                        pendingLabel={action.pending}
                        status={`${action.pending} product assignment`}
                        onClick={submit}
                    >
                        {action.label}
                    </PendingActionButton>
                ) : (
                    selected && (
                        <SaveButton
                            draft
                            data-test="assignment-draft-save"
                            form="assignment-draft"
                            processing={processing}
                            disabled={
                                data.area === intendedArea(item) ||
                                (!item?.draft && keepCurrent)
                            }
                        />
                    )
                )
            }
        >
            {selected ? (
                <>
                    <div className="rounded-lg border bg-muted/40 p-4">
                        <AssignmentDetails {...selected} branch={branch} />
                    </div>
                    {review ? (
                        <p>
                            {review === 'apply'
                                ? 'Applies the draft when you confirm now. The branch stays pending.'
                                : review === 'remove'
                                  ? `The current assignment won’t change. ${item?.draft ? 'Your newer draft will stay in place.' : 'The queued change will return to drafts.'}`
                                  : 'Next resource cutoff only. Confirming queues the draft without changing the current assignment.'}
                        </p>
                    ) : (
                        <form
                            id="assignment-draft"
                            className="space-y-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                submit();
                            }}
                        >
                            <fieldset
                                className="space-y-2"
                                disabled={processing}
                            >
                                <legend className="font-medium">
                                    Principal work area
                                </legend>
                                {choices.map((id) => (
                                    <label
                                        key={id ?? 'none'}
                                        className="flex cursor-pointer items-center gap-3 rounded-lg border p-3 wrap-anywhere hover:bg-muted/40 has-checked:border-primary has-checked:bg-muted/50"
                                    >
                                        <input
                                            type="radio"
                                            name="area"
                                            className="size-4 shrink-0 accent-primary"
                                            checked={id === data.area}
                                            onChange={() =>
                                                form.setData('area', id)
                                            }
                                        />
                                        {assignmentLabel(branch, id, true)}
                                    </label>
                                ))}
                                <InputError message={form.errors.area} />
                            </fieldset>
                            <p className="text-muted-foreground">
                                {clearsDraft
                                    ? 'Saving clears this draft. The current assignment and queue won’t change.'
                                    : keepCurrent && item?.queued
                                      ? 'To keep the current assignment, cancel and choose Remove from queue.'
                                      : branch.initialSetup
                                        ? 'You can apply this draft now after review. Saving alone won’t apply it.'
                                        : 'Next resource cutoff only. Saving a draft won’t change the current assignment or the queue.'}
                            </p>
                        </form>
                    )}
                    {dependency && review !== 'remove' && !clearsDraft && (
                        <p className="rounded-lg bg-muted p-3 wrap-anywhere">
                            The queued changes to {dependency.name} and this
                            assignment must take effect together.
                        </p>
                    )}
                </>
            ) : !products.length ? (
                <p className="rounded-lg border border-dashed p-6 text-center text-muted-foreground">
                    No products yet. Add a product in Products to assign a work
                    area.
                </p>
            ) : (
                <>
                    <p className="text-muted-foreground">
                        {areas.length || !editable
                            ? 'Each product can have one optional work area at this branch.'
                            : branch.initialSetup
                              ? 'Apply an active work area before assigning products.'
                              : 'Queue an active work area before assigning products.'}
                    </p>
                    <div className="relative">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            aria-label="Search products"
                            placeholder="Search products"
                            className="pl-9"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                        />
                    </div>
                    {!matches.length && (
                        <p className="text-center text-muted-foreground">
                            No matching products.
                        </p>
                    )}
                    <ul className="divide-y border-t">
                        {matches.map((product) => {
                            const assignment = assignments.get(product.id);
                            function open(step?: keyof typeof actions) {
                                setSelected({ product, assignment });
                                setReview(step);
                                form.setData('area', intendedArea(assignment));
                            }
                            return (
                                <li
                                    key={product.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-4 last:pb-0"
                                >
                                    <AssignmentDetails
                                        product={product}
                                        assignment={assignment}
                                        branch={branch}
                                    />
                                    {editable && (
                                        <div className="flex flex-wrap gap-2">
                                            {(areas.length > 0 ||
                                                assignment?.areaId ||
                                                assignment?.draft) && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() => open()}
                                                >
                                                    {assignment?.draft
                                                        ? 'Edit draft'
                                                        : assignment?.areaId ||
                                                            assignment?.queued
                                                          ? 'Edit'
                                                          : 'Assign'}
                                                </Button>
                                            )}
                                            {assignment?.queued && (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        open('remove')
                                                    }
                                                >
                                                    Remove from queue
                                                </Button>
                                            )}
                                            {assignment?.draft?.valid && (
                                                <Button
                                                    size="sm"
                                                    onClick={() =>
                                                        open(
                                                            branch.initialSetup
                                                                ? 'apply'
                                                                : assignment.queued
                                                                  ? 'replace'
                                                                  : 'queue',
                                                        )
                                                    }
                                                >
                                                    Review
                                                </Button>
                                            )}
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </>
            )}
        </ResourceDialog>
    );
}
