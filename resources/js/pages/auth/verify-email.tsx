import { Form, Head } from '@inertiajs/react';
import AuthSubmitButton from '@/components/auth-submit-button';
import TextLink from '@/components/text-link';
import { accountLoggedOut } from '@/lib/browser-mode';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    return (
        <>
            <Head title="Email verification" />

            {status === 'verification-link-sent' && (
                <div
                    role="status"
                    className="rounded-md border bg-muted p-3 text-sm text-foreground"
                >
                    A new verification link has been sent to your email address.
                </div>
            )}

            <Form {...send.form()}>
                {({ processing }) => (
                    <AuthSubmitButton
                        processing={processing}
                        pendingLabel="Sending verification email"
                        data-test="resend-verification-button"
                    >
                        Resend verification email
                    </AuthSubmitButton>
                )}
            </Form>
            <div className="text-center text-sm">
                <TextLink href={logout()} onSuccess={accountLoggedOut}>
                    Sign out
                </TextLink>
            </div>
        </>
    );
}

VerifyEmail.layout = {
    title: 'Verify your email',
    description: 'Open the link we emailed you to verify your Mechero account.',
};
