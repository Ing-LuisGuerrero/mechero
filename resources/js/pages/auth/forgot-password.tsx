import { Form, Head } from '@inertiajs/react';
import AuthSubmitButton from '@/components/auth-submit-button';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string }) {
    return (
        <>
            <Head title="Forgot password" />

            {status && (
                <div
                    role="status"
                    className="rounded-md border bg-muted p-3 text-sm text-foreground"
                >
                    {status}
                </div>
            )}

            <div className="space-y-6">
                <Form {...email.form()} className="grid gap-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    required
                                    autoComplete="email"
                                    aria-invalid={!!errors.email}
                                    aria-describedby={
                                        errors.email ? 'email-error' : undefined
                                    }
                                    autoFocus
                                    placeholder="email@example.com"
                                />

                                <InputError
                                    id="email-error"
                                    role="alert"
                                    message={errors.email}
                                />
                            </div>

                            <AuthSubmitButton
                                processing={processing}
                                pendingLabel="Sending reset link"
                                data-test="email-password-reset-link-button"
                            >
                                Send reset link
                            </AuthSubmitButton>
                        </>
                    )}
                </Form>

                <div className="space-x-1 text-center text-sm text-muted-foreground">
                    <TextLink href={login()}>Back to sign in</TextLink>
                </div>
            </div>
        </>
    );
}

ForgotPassword.layout = {
    title: 'Forgot password',
    description: 'Enter your account email to request a reset link.',
};
