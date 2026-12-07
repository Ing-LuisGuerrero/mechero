import type { FormComponentRef } from '@inertiajs/core';
import { Form } from '@inertiajs/react';
import { useRef, useState } from 'react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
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
import { Label } from '@/components/ui/label';

export default function DeleteUser() {
    const passwordInput = useRef<HTMLInputElement>(null);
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
                description="Permanently delete your account and its data. This cannot be undone."
            />
            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (!form.current?.processing) setOpen(next);
                }}
            >
                <DialogTrigger asChild>
                    <Button variant="outline" data-test="delete-user-button">
                        Delete account
                    </Button>
                </DialogTrigger>
                <DialogContent className="rounded-xl bg-card">
                    <DialogTitle>Delete your account?</DialogTitle>
                    <DialogDescription>
                        Enter your password to permanently delete your account
                        and its data. This cannot be undone.
                    </DialogDescription>

                    <Form
                        ref={form}
                        {...ProfileController.destroy.form()}
                        options={{
                            preserveScroll: true,
                        }}
                        onError={() => passwordInput.current?.focus()}
                        resetOnSuccess
                        className="space-y-6"
                    >
                        {({ resetAndClearErrors, processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="password">Password</Label>

                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        readOnly={processing}
                                        ref={passwordInput}
                                        aria-invalid={!!errors.password}
                                        aria-describedby={
                                            errors.password
                                                ? 'delete-password-error'
                                                : undefined
                                        }
                                        autoComplete="current-password"
                                    />

                                    <InputError
                                        id="delete-password-error"
                                        message={errors.password}
                                    />
                                </div>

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
        </section>
    );
}
