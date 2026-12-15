import { Form, Head } from '@inertiajs/react';
import { useEffect } from 'react';
import AuthSubmitButton from '@/components/auth-submit-button';
import InputError from '@/components/input-error';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import SecureLoginLink from '@/components/secure-login-link';
import TextLink from '@/components/text-link';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { pairingFragment, storeLoginPairing } from '@/lib/login-pairing';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { login, loginOptions } from '@/routes/passkey';
import { request } from '@/routes/password';

type Props = {
    status?: string;
    canResetPassword: boolean;
    destination?: string;
    localHttp: boolean;
};

function LoginFields({
    canResetPassword,
    processing,
    errors = {},
}: {
    canResetPassword: boolean;
    processing: boolean;
    errors?: { email?: string; password?: string };
}) {
    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="email">Email address</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    required
                    autoFocus
                    aria-invalid={!!errors.email}
                    aria-describedby={errors.email ? 'email-error' : undefined}
                    autoComplete="username"
                    placeholder="email@example.com"
                />
                <InputError
                    id="email-error"
                    role="alert"
                    message={errors.email}
                />
            </div>
            <div className="grid gap-2">
                <div className="flex items-center">
                    <Label htmlFor="password">Password</Label>
                    {canResetPassword && (
                        <TextLink href={request()} className="ml-auto text-sm">
                            Forgot password?
                        </TextLink>
                    )}
                </div>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    aria-invalid={!!errors.password}
                    aria-describedby={
                        errors.password ? 'password-error' : undefined
                    }
                    autoComplete="current-password"
                    placeholder="Password"
                />
                <InputError
                    id="password-error"
                    role="alert"
                    message={errors.password}
                />
            </div>
            <AuthSubmitButton
                processing={processing}
                pendingLabel="Signing in"
                data-test="login-button"
            >
                Sign in
            </AuthSubmitButton>
            <div className="text-center text-sm text-muted-foreground">
                Don't have an account?{' '}
                <TextLink href={register()} data-test="register-link">
                    Sign up
                </TextLink>
            </div>
        </>
    );
}

export default function Login({
    status,
    canResetPassword,
    destination,
    localHttp,
}: Props) {
    const url =
        typeof window === 'undefined' ? undefined : new URL(location.href);
    useEffect(() => {
        const capture = () =>
            storeLoginPairing(
                destination === '/dashboard'
                    ? pairingFragment(location.hash)
                    : '',
            );
        capture();
        window.addEventListener('hashchange', capture);
        return () => window.removeEventListener('hashchange', capture);
    }, [destination]);
    if (
        destination &&
        !localHttp &&
        url?.protocol === 'http:' &&
        !window.isSecureContext
    ) {
        return (
            <SecureLoginLink
                destination={destination + pairingFragment(url.hash)}
            />
        );
    }
    const query =
        destination && url
            ? {
                  dashboard: url.searchParams.get('dashboard'),
                  restaurant: url.searchParams.get('restaurant'),
                  section: url.searchParams.get('section'),
              }
            : undefined;
    return (
        <>
            <Head title="Sign in" />
            {status && (
                <div
                    role="status"
                    className="rounded-md border bg-muted p-3 text-sm text-foreground"
                >
                    {status}
                </div>
            )}
            <PasskeyVerify
                routes={{ options: loginOptions(), submit: login({ query }) }}
            />
            <Form
                {...store.form({ query })}
                resetOnSuccess={['password']}
                className="grid gap-6"
            >
                {({ processing, errors }) => (
                    <LoginFields
                        canResetPassword={canResetPassword}
                        processing={processing}
                        errors={errors}
                    />
                )}
            </Form>
        </>
    );
}

Login.layout = {
    title: 'Sign in',
    description: 'Manage your restaurants and account settings.',
};
