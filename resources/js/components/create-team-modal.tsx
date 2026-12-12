import type { FormComponentRef } from '@inertiajs/core';
import { Form } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useRef, useState } from 'react';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/teams';

export default function CreateTeamModal({ children }: PropsWithChildren) {
    const [open, setOpen] = useState(false);
    const form = useRef<FormComponentRef>(null);

    return (
        <Dialog
            open={open}
            onOpenChange={(nextOpen) => {
                if (!form.current?.processing) setOpen(nextOpen);
            }}
        >
            <DialogTrigger asChild>{children}</DialogTrigger>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <Form
                    ref={form}
                    key={String(open)}
                    {...store.form()}
                    className="space-y-6"
                    onSuccess={() => setOpen(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>Create a restaurant</DialogTitle>
                                <DialogDescription>
                                    Your first branch starts as headquarters. It
                                    stays pending until setup is complete.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-2">
                                <Label htmlFor="name">Restaurant name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    data-test="create-team-name"
                                    placeholder="La Parrilla"
                                    maxLength={255}
                                    readOnly={processing}
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>

                            <MenuAddress
                                processing={processing}
                                errors={errors}
                            />

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        disabled={processing}
                                    >
                                        Cancel
                                    </Button>
                                </DialogClose>

                                <PendingActionButton
                                    type="submit"
                                    data-test="create-team-submit"
                                    processing={processing}
                                    pendingLabel="Creating"
                                    status="Creating restaurant"
                                >
                                    Create restaurant
                                </PendingActionButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function MenuAddress({
    processing,
    errors,
}: {
    processing: boolean;
    errors: Record<string, string>;
}) {
    const [restaurant, setRestaurant] = useState('');
    const [branch, setBranch] = useState('main');

    return (
        <fieldset className="min-w-0 space-y-3">
            <legend className="text-sm font-medium">
                Permanent menu address
            </legend>
            <p className="text-sm text-muted-foreground">
                Use lowercase letters, numbers and hyphens. You can change the
                names later, but these links stay fixed.
            </p>
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor="restaurant_slug">Restaurant slug</Label>
                    <Input
                        id="restaurant_slug"
                        name="restaurant_slug"
                        value={restaurant}
                        onChange={(event) => setRestaurant(event.target.value)}
                        placeholder="la-parrilla"
                        autoCapitalize="none"
                        maxLength={255}
                        readOnly={processing}
                        required
                    />
                    <InputError message={errors.restaurant_slug} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="branch_slug">First branch slug</Label>
                    <Input
                        id="branch_slug"
                        name="branch_slug"
                        value={branch}
                        onChange={(event) => setBranch(event.target.value)}
                        placeholder="main"
                        autoCapitalize="none"
                        maxLength={255}
                        readOnly={processing}
                        required
                    />
                    <InputError message={errors.branch_slug} />
                </div>
            </div>
            <p className="rounded-md bg-muted px-3 py-2 font-mono text-sm wrap-anywhere">
                /{restaurant || 'la-parrilla'}/menu/{branch || 'main'}
            </p>
        </fieldset>
    );
}
