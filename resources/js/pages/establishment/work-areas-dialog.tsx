import { useForm } from '@inertiajs/react';
import { ChefHat } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    applyWorkArea,
    queueWorkArea,
    unqueueWorkArea,
    workAreaDraft,
} from '@/routes/establishment';
import type { ServiceSetup } from './branch-service';
import { useProfileSubmission } from './profile-dialog';
import ResourceDialog, {
    AreaImpact,
    areaLabel,
    availability,
    type WorkArea,
} from './resource-dialog';

type Review = {
    area: WorkArea;
    action: 'apply' | 'queue' | 'replace' | 'remove';
};

const actions = {
    apply: {
        title: 'Apply this work area now?',
        label: 'Apply now',
        pending: 'Applying',
        route: applyWorkArea,
    },
    queue: {
        title: 'Queue this work area?',
        label: 'Queue change',
        pending: 'Queueing',
        route: queueWorkArea,
    },
    replace: {
        title: 'Replace the queued change?',
        label: 'Replace queued change',
        pending: 'Replacing',
        route: queueWorkArea,
    },
    remove: {
        title: 'Remove from queue?',
        label: 'Remove from queue',
        pending: 'Removing',
        route: unqueueWorkArea,
    },
};

function AreaReview({
    area,
    action,
    branch,
}: Review & { branch: ServiceSetup }) {
    const target = action === 'remove' ? area.effective : area.draft;
    const losesTarget =
        !target?.active &&
        branch.areaAssignments.some((item) => item.queued?.areaId === area.id);
    return (
        <>
            <p>
                {action === 'apply'
                    ? 'Applies when you confirm now. The branch stays pending.'
                    : action === 'remove'
                      ? `Current settings won’t change. ${area.draft ? 'Your newer draft will stay in place.' : 'The queued change will return to drafts.'}`
                      : 'Next resource cutoff only. Confirming updates the queue without changing the current work area.'}
            </p>
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-lg border bg-muted/40 p-4 wrap-anywhere">
                <dt className="text-muted-foreground">Work area</dt>
                <dd>#{area.id}</dd>
                <dt className="text-muted-foreground">Current</dt>
                <dd>{areaLabel(area.effective)}</dd>
                {area.queued && (
                    <>
                        <dt className="text-muted-foreground">Queued</dt>
                        <dd>{areaLabel(area.queued)}</dd>
                    </>
                )}
                {area.draft && (
                    <>
                        <dt className="text-muted-foreground">
                            {action === 'remove' ? 'Draft' : 'Proposed'}
                        </dt>
                        <dd className="font-semibold">
                            {areaLabel(area.draft)}
                        </dd>
                    </>
                )}
            </dl>
            {target && !target.active && (
                <AreaImpact branch={branch} areaId={area.id} />
            )}
            {losesTarget && (
                <p className="text-amber-800 dark:text-amber-300">
                    This change will block the cutoff. A queued product
                    assignment needs this area to be active.
                </p>
            )}
        </>
    );
}

function AreaRow({
    area,
    editable,
    edit,
    review,
    initial,
}: {
    area: WorkArea;
    editable: boolean;
    edit: () => void;
    review: (action: Review['action']) => void;
    initial: boolean;
}) {
    return (
        <li className="space-y-3 py-4 last:pb-0">
            <div className="space-y-1 wrap-anywhere">
                <div className="flex items-baseline justify-between gap-2">
                    <h3 className="font-semibold">
                        {(area.effective ?? area.queued ?? area.draft)!.name}
                    </h3>
                    <span className="shrink-0 text-xs text-muted-foreground">
                        #{area.id}
                    </span>
                </div>
                <p className="text-xs text-muted-foreground">
                    {area.effective
                        ? `${availability(area.effective.active)} · Applied ${area.appliedAt}`
                        : 'Not applied'}
                </p>
                {area.queued && (
                    <p className="font-medium text-sky-800 dark:text-sky-300">
                        Queued → {areaLabel(area.queued)}
                    </p>
                )}
                {area.draft && (
                    <p className="font-medium">
                        Draft → {areaLabel(area.draft)}
                    </p>
                )}
            </div>
            {editable && (
                <div className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" onClick={edit}>
                        {area.draft ? 'Edit draft' : 'Edit'}
                    </Button>
                    {area.queued && (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => review('remove')}
                        >
                            Remove from queue
                        </Button>
                    )}
                    {area.draft && (
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                review(
                                    initial
                                        ? 'apply'
                                        : area.queued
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
}

export default function WorkAreasDialog({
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
    const [editing, setEditing] = useState<WorkArea | null>();
    const [review, setReview] = useState<Review>();
    const form = useForm({ name: '', active: true });
    const { data, processing } = form;
    const initial = branch.initialSetup;
    const inEditor = editing !== undefined;
    const original = editing?.draft ?? editing?.queued ?? editing?.effective;
    const unchanged =
        original &&
        data.name.trim() === original.name &&
        data.active === original.active;
    const action = review && actions[review.action];
    const target: [string, string] = [restaurant, branch.slug];

    function reset() {
        setEditing(undefined);
        setReview(undefined);
        form.resetAndClearErrors();
    }

    function submit() {
        if (!editable || processing) return;
        const done = { ...options, onSuccess: reset };
        if (review && action) {
            form.transform(() => ({
                revision: review.area.revision,
                confirmed: true,
            }));
            return form.submit(action.route([...target, review.area.id]), done);
        }
        form.transform((values) => ({
            ...values,
            revision,
            work_area: editing?.id,
        }));
        form.submit(workAreaDraft(target), done);
    }

    return (
        <ResourceDialog
            branch={branch}
            editable={editable}
            close={close}
            cancel={review || inEditor ? reset : undefined}
            submission={form}
            title={
                action?.title ??
                (inEditor
                    ? editing
                        ? 'Edit work area'
                        : 'Add work area'
                    : 'Work areas')
            }
            add={{ label: 'Add work area', open: () => setEditing(null) }}
            action={
                action ? (
                    <PendingActionButton
                        processing={processing}
                        pendingLabel={action.pending}
                        status={`${action.pending} work area change`}
                        onClick={submit}
                    >
                        {action.label}
                    </PendingActionButton>
                ) : (
                    inEditor && (
                        <SaveButton
                            draft
                            data-test="work-area-draft-save"
                            form="work-area-draft"
                            processing={processing}
                            disabled={!data.name.trim() || !!unchanged}
                        />
                    )
                )
            }
        >
            {review ? (
                <AreaReview {...review} branch={branch} />
            ) : inEditor ? (
                <form
                    id="work-area-draft"
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="work-area-name">Work area name</Label>
                        <Input
                            id="work-area-name"
                            placeholder="Kitchen"
                            autoFocus
                            required
                            maxLength={255}
                            readOnly={processing}
                            value={data.name}
                            aria-invalid={!!form.errors.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <fieldset disabled={processing} className="space-y-2">
                        <legend className="font-medium">Status</legend>
                        <div className="flex gap-2">
                            {[true, false].map((active) => (
                                <label
                                    key={String(active)}
                                    className="flex flex-1 items-center gap-2 rounded-lg border p-3 has-checked:border-primary has-checked:bg-muted/40"
                                >
                                    <input
                                        type="radio"
                                        name="status"
                                        className="size-4 accent-primary"
                                        checked={data.active === active}
                                        onChange={() =>
                                            form.setData('active', active)
                                        }
                                    />
                                    {availability(active)}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <p className="text-muted-foreground">
                        {initial
                            ? 'You can apply this draft now after review. Saving alone won’t apply it.'
                            : 'Next resource cutoff only. Saving a draft won’t change the current work area or the queue.'}
                    </p>
                    {editing?.queued && (
                        <p className="wrap-anywhere">
                            Already queued: {areaLabel(editing.queued)}
                        </p>
                    )}
                </form>
            ) : branch.workAreas.length ? (
                <ul className="divide-y border-t">
                    {branch.workAreas.map((area) => (
                        <AreaRow
                            key={area.id}
                            area={area}
                            initial={initial}
                            editable={editable}
                            edit={() => {
                                form.setData(
                                    area.draft ??
                                        area.queued ??
                                        area.effective!,
                                );
                                setEditing(area);
                            }}
                            review={(action) => setReview({ action, area })}
                        />
                    ))}
                </ul>
            ) : (
                <div className="rounded-lg border border-dashed p-6 text-center">
                    <ChefHat className="mx-auto mb-2 size-6 text-muted-foreground" />
                    <p className="font-medium">No work areas yet</p>
                    <p className="mt-1 text-muted-foreground">
                        Set up preparation stations like Bar or Kitchen. They’re
                        optional for activation.
                    </p>
                </div>
            )}
        </ResourceDialog>
    );
}
