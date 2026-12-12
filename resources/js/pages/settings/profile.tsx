import { Form, Head, useForm, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser, { type DeletionReview } from '@/components/delete-user';
import InputError from '@/components/input-error';
import PendingActionButton from '@/components/pending-action-button';
import SaveButton from '@/components/save-button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { edit } from '@/routes/profile';
import type { Auth } from '@/types';
import { send } from '@/routes/verification';

type PageProps = {
    auth: Auth;
};

export default function Profile({
    deletion,
    mustVerifyEmail,
    status,
}: {
    deletion: DeletionReview;
    mustVerifyEmail: boolean;
    status?: string;
}) {
    const { auth } = usePage<PageProps>().props;
    const verification = useForm({});

    return (
        <>
            <Head title="Profile settings" />

            <div className="space-y-4">
                <section
                    aria-labelledby="profile-heading"
                    className="space-y-6 rounded-xl border bg-card p-5 sm:p-6"
                >
                    <header className="space-y-1">
                        <h1
                            id="profile-heading"
                            className="text-2xl font-semibold tracking-tight"
                        >
                            Profile
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Update the name and email address on your account.
                        </p>
                    </header>

                    <Form
                        {...ProfileController.update.form()}
                        setDefaultsOnSuccess
                        options={{
                            preserveScroll: true,
                        }}
                        className="space-y-6"
                    >
                        {({ processing, errors, wasSuccessful, isDirty }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>

                                    <Input
                                        id="name"
                                        className="h-11"
                                        aria-invalid={!!errors.name}
                                        aria-describedby={
                                            errors.name
                                                ? 'name-error'
                                                : undefined
                                        }
                                        defaultValue={auth.user.name}
                                        readOnly={processing}
                                        name="name"
                                        required
                                        autoComplete="name"
                                        placeholder="Full name"
                                    />

                                    <InputError
                                        id="name-error"
                                        message={errors.name}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="email">Email address</Label>

                                    <Input
                                        id="email"
                                        type="email"
                                        className="h-11"
                                        aria-invalid={!!errors.email}
                                        aria-describedby={
                                            errors.email
                                                ? 'email-error'
                                                : undefined
                                        }
                                        defaultValue={auth.user.email}
                                        readOnly={processing}
                                        name="email"
                                        required
                                        autoComplete="username"
                                        placeholder="Email address"
                                    />

                                    <InputError
                                        id="email-error"
                                        message={errors.email}
                                    />
                                </div>

                                {mustVerifyEmail &&
                                    auth.user.email_verified_at === null && (
                                        <div className="space-y-2 rounded-md border bg-muted p-3 text-sm">
                                            <p>
                                                Your email address is not
                                                verified.
                                            </p>
                                            <PendingActionButton
                                                type="button"
                                                variant="outline"
                                                className="w-48 max-w-full"
                                                processing={
                                                    verification.processing
                                                }
                                                pendingLabel="Sending"
                                                status="Sending verification email."
                                                onClick={() =>
                                                    verification.submit(
                                                        send(),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                Resend verification email
                                            </PendingActionButton>

                                            {!verification.processing &&
                                                status ===
                                                    'verification-link-sent' && (
                                                    <div
                                                        role="status"
                                                        className="text-muted-foreground"
                                                    >
                                                        A new verification link
                                                        has been sent to your
                                                        email address.
                                                    </div>
                                                )}
                                        </div>
                                    )}

                                <div className="flex flex-wrap items-center gap-3 border-t pt-4">
                                    <SaveButton
                                        processing={processing}
                                        successMessage={
                                            wasSuccessful && !isDirty
                                                ? 'Profile saved.'
                                                : undefined
                                        }
                                        data-test="update-profile-button"
                                    />
                                </div>
                            </>
                        )}
                    </Form>
                </section>
                <DeleteUser review={deletion} />
            </div>
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'Profile settings',
            href: edit(),
        },
    ],
};
