import { Form, Head, Link, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/delete-user';
import InputError from '@/components/input-error';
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
    mustVerifyEmail,
    status,
}: {
    mustVerifyEmail: boolean;
    status?: string;
}) {
    const { auth } = usePage<PageProps>().props;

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
                        options={{
                            preserveScroll: true,
                        }}
                        className="space-y-6"
                    >
                        {({ processing, errors }) => (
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
                                                verified.{' '}
                                                <Link
                                                    href={send()}
                                                    as="button"
                                                    type="button"
                                                    className="rounded-sm font-medium underline underline-offset-4 focus-visible:outline-ring"
                                                >
                                                    Resend verification email
                                                </Link>
                                            </p>

                                            {status ===
                                                'verification-link-sent' && (
                                                <div
                                                    role="status"
                                                    className="text-muted-foreground"
                                                >
                                                    A new verification link has
                                                    been sent to your email
                                                    address.
                                                </div>
                                            )}
                                        </div>
                                    )}

                                <div className="flex items-center border-t pt-4">
                                    <SaveButton
                                        processing={processing}
                                        data-test="update-profile-button"
                                    />
                                </div>
                            </>
                        )}
                    </Form>
                </section>
                <DeleteUser />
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
