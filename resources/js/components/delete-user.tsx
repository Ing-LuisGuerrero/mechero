import type { FormComponentRef } from '@inertiajs/core';
import { Form } from '@inertiajs/react';
import { useRef, useState } from 'react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import ConfirmAccount from '@/components/confirm-account';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { accountLoggedOut } from '@/lib/browser-mode';

export type DeletionReview =
    | { blocked: string }
    | {
          attempt: string;
          revision: string;
          requiresMfa: boolean;
          restaurants: { name: string; status: string }[];
          pending: number;
      };

export default function DeleteUser({ review }: { review: DeletionReview }) {
    const [recovery, setRecovery] = useState(false);
    const form = useRef<FormComponentRef>(null);
    const [open, setOpen] = useState(false);

    return (
        <section
            aria-label="Delete account"
            className="space-y-4 rounded-xl border bg-card p-5 sm:p-6"
        >
            <Heading
                variant="small"
                title="Delete account"
                description={
                    'blocked' in review
                        ? review.blocked
                        : 'Review what happens to your restaurant access before you delete your account.'
                }
            />
            {!('blocked' in review) && (
                <Dialog
                    open={open}
                    onOpenChange={(next) => {
                        if (form.current?.processing) return;
                        setRecovery(false);
                        setOpen(next);
                    }}
                >
                    <DialogTrigger asChild>
                        <Button
                            variant="outline"
                            data-test="delete-user-button"
                        >
                            Delete account
                        </Button>
                    </DialogTrigger>
                    <DialogContent className="max-h-[90dvh] overflow-y-auto rounded-xl bg-card">
                        <DialogTitle>Delete your account?</DialogTitle>
                        <DialogDescription>
                            This permanently signs you out on every device and
                            removes your sign-in details and Service PINs. You
                            cannot undo this.
                        </DialogDescription>
                        {review.restaurants.length > 0 && (
                            <div className="space-y-2 text-sm">
                                <p className="font-medium">
                                    You’ll leave these restaurants
                                </p>
                                <ul className="divide-y rounded-lg border px-3">
                                    {review.restaurants.map(
                                        ({ name, status }, index) => (
                                            <li
                                                key={index}
                                                className="flex items-center justify-between gap-3 py-2"
                                            >
                                                <span className="break-all">
                                                    {name}
                                                </span>
                                                <span className="text-muted-foreground capitalize">
                                                    {status}
                                                </span>
                                            </li>
                                        ),
                                    )}
                                </ul>
                                <p className="text-muted-foreground">
                                    Owners will be notified. You’ll need a new
                                    account and invitation to return.
                                </p>
                            </div>
                        )}
                        {review.pending > 0 && (
                            <p className="text-sm">
                                Pending invitations and reactivation requests
                                that will be cancelled: {review.pending}.
                            </p>
                        )}
                        <p className="text-sm text-muted-foreground">
                            Retained records will show “Deleted account” instead
                            of your name. Backup copies may take longer to
                            expire.
                        </p>

                        <Form
                            ref={form}
                            {...ProfileController.destroy.form()}
                            options={{
                                preserveScroll: true,
                            }}
                            resetOnError
                            resetOnSuccess
                            onSuccess={({ flash }) => {
                                if (flash.accountDeleted) accountLoggedOut();
                            }}
                            className="space-y-6"
                        >
                            {({ resetAndClearErrors, processing, errors }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="attempt"
                                        value={review.attempt}
                                    />
                                    <input
                                        type="hidden"
                                        name="revision"
                                        value={review.revision}
                                    />
                                    <ConfirmAccount
                                        requiresMfa={review.requiresMfa}
                                        processing={processing}
                                        recovery={recovery}
                                        setRecovery={setRecovery}
                                    />
                                    <InputError
                                        role="alert"
                                        message={Object.values(errors)[0]}
                                    />

                                    <DialogFooter className="gap-2">
                                        <DialogClose asChild>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                disabled={processing}
                                                onClick={() =>
                                                    resetAndClearErrors()
                                                }
                                            >
                                                Cancel
                                            </Button>
                                        </DialogClose>

                                        <PendingActionButton
                                            variant="destructive"
                                            processing={processing}
                                            pendingLabel="Deleting"
                                            status="Deleting your account."
                                            type="submit"
                                            data-test="confirm-delete-user-button"
                                        >
                                            Delete account
                                        </PendingActionButton>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}
        </section>
    );
}
