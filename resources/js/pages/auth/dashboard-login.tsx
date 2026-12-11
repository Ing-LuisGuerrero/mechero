import { Head } from '@inertiajs/react';
import {
    startAuthentication,
    WebAuthnAbortService,
    type PublicKeyCredentialRequestOptionsJSON,
} from '@simplewebauthn/browser';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import AuthSubmitButton from '@/components/auth-submit-button';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import PendingActionButton from '@/components/pending-action-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';

type PendingLogin = { attempt_id: number; requires_mfa: boolean };
type PasskeyChallenge = {
    challenge_id: number;
    options: PublicKeyCredentialRequestOptionsJSON;
};

class LoginRequestError extends Error {
    constructor(
        message: string,
        readonly status: number,
    ) {
        super(message);
    }
}

async function request<T>(
    path: string,
    method: 'POST' | 'DELETE',
    input: object,
): Promise<T> {
    // Hold the browser-profile lock through response-body reading. Do not abort
    // mutations on unmount: a late Set-Cookie must finish before the next write.
    return navigator.locks.request('mechero-dashboard-login', async () => {
        const options = {
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: { Accept: 'application/json' },
        } satisfies RequestInit;
        const bootstrap = await fetch('/dashboard-auth', options);
        if (!bootstrap.ok) {
            throw new Error('Could not prepare secure sign-in. Start again.');
        }
        const { csrf_token } = (await bootstrap.json()) as {
            csrf_token: string;
        };
        const response = await fetch(`/dashboard-auth/${path}`, {
            ...options,
            method,
            headers: {
                ...options.headers,
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf_token,
            },
            body: JSON.stringify(input),
        });
        if (response.status === 204) return undefined as T;
        const body = (await response.json()) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        if (!response.ok) {
            throw new LoginRequestError(
                response.status === 429
                    ? 'Too many attempts. Please wait before trying again.'
                    : (Object.values(body.errors ?? {}).flat()[0] ??
                          body.message ??
                          'Sign-in failed. Start again.'),
                response.status,
            );
        }
        return body as T;
    });
}

export default function DashboardLogin() {
    const [pending, setPending] = useState<PendingLogin | null>(null);
    const [challenge, setChallenge] = useState<number | null>(null);
    const [complete, setComplete] = useState(false);
    const [recovery, setRecovery] = useState(false);
    const [code, setCode] = useState('');
    const [error, setError] = useState('');
    const [action, setAction] = useState<
        'password' | 'passkey' | 'verify' | 'cancel' | null
    >(null);
    const [supported, setSupported] = useState(true);
    const busy = useRef(false);
    const alive = useRef(true);
    const processing = action !== null;

    useEffect(() => {
        alive.current = true;
        setSupported('locks' in navigator);
        return () => {
            alive.current = false;
            WebAuthnAbortService.cancelCeremony();
        };
    }, []);

    async function run(
        next: NonNullable<typeof action>,
        operation: () => Promise<void>,
    ) {
        if (busy.current || !('locks' in navigator)) return;
        busy.current = true;
        setAction(next);
        setError('');
        try {
            await operation();
        } catch (failure) {
            if (!alive.current) return;
            const retryable =
                failure instanceof LoginRequestError &&
                [422, 429].includes(failure.status);
            if (!retryable) {
                setPending(null);
                setChallenge(null);
            }
            setError(
                failure instanceof LoginRequestError
                    ? failure.message
                    : 'We could not confirm the result. Start again. No request was retried.',
            );
        } finally {
            if (alive.current) {
                setCode('');
                setAction(null);
            }
            busy.current = false;
        }
    }

    async function acceptPrimary(login: PendingLogin) {
        if (!alive.current) return;
        setChallenge(null);
        setRecovery(false);
        setPending(login);
        if (!login.requires_mfa) {
            await finish(login);
        }
    }

    async function finish(login: PendingLogin, factor: object = {}) {
        await request<void>('complete', 'POST', {
            attempt_id: login.attempt_id,
            ...factor,
        });
        if (alive.current) {
            setPending(null);
            setComplete(true);
        }
    }

    function password(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        const input = {
            email: data.get('email') as string,
            password: data.get('password') as string,
        };
        (form.elements.namedItem('password') as HTMLInputElement).value = '';
        void run('password', async () => {
            await acceptPrimary(
                await request<PendingLogin>('password', 'POST', input),
            );
        });
    }

    function passkey() {
        void run('passkey', async () => {
            const options = await request<PasskeyChallenge>(
                'passkey-challenge',
                'POST',
                {},
            );
            if (!alive.current) return;
            setChallenge(options.challenge_id);
            let credential;
            try {
                credential = await startAuthentication({
                    optionsJSON: options.options,
                });
            } catch {
                if (!alive.current) return;
                setAction('cancel');
                await request<void>('passkey-challenge', 'DELETE', {
                    challenge_id: options.challenge_id,
                });
                setChallenge(null);
                setError(
                    'Passkey sign-in cancelled. You can try again or use your password.',
                );
                return;
            }
            if (!alive.current) return;
            setChallenge(null);
            await acceptPrimary(
                await request<PendingLogin>('passkey', 'POST', {
                    challenge_id: options.challenge_id,
                    credential,
                }),
            );
        });
    }

    function cancel() {
        if (challenge !== null && action === 'passkey') {
            WebAuthnAbortService.cancelCeremony();
            return;
        }
        if (pending === null) return;
        void run('cancel', async () => {
            await request<void>('pending', 'DELETE', {
                attempt_id: pending.attempt_id,
            });
            setPending(null);
            setRecovery(false);
        });
    }

    return (
        <>
            <Head title="Dashboard sign-in" />
            {!supported && (
                <p role="alert">
                    This browser cannot coordinate secure sign-in across tabs.
                    Use a browser with Web Locks support over HTTPS.
                </p>
            )}
            <InputError role="alert" id="login-error" message={error} />
            {complete ? (
                <div className="grid gap-4" role="status">
                    <h2 className="font-semibold">
                        Dashboard sign-in complete
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Your Dashboard session is ready. Restaurant selection is
                        not connected yet. Your account sign-in has not changed.
                    </p>
                    <Button
                        variant="outline"
                        onClick={() => setComplete(false)}
                    >
                        Sign in as someone else
                    </Button>
                </div>
            ) : pending?.requires_mfa ? (
                <form
                    className="grid gap-6"
                    aria-describedby={error ? 'login-error' : undefined}
                    onSubmit={(event) => {
                        event.preventDefault();
                        void run('verify', () =>
                            finish(
                                pending,
                                recovery ? { recovery_code: code } : { code },
                            ),
                        );
                    }}
                >
                    <fieldset disabled={processing} className="grid gap-6">
                        <p className="text-sm text-muted-foreground">
                            Verify your identity within five minutes of signing
                            in. Incorrect codes do not extend this time.
                        </p>
                        <div className="grid gap-2">
                            <Label htmlFor="code">
                                {recovery
                                    ? 'Recovery code'
                                    : 'Authenticator code'}
                            </Label>
                            {recovery ? (
                                <Input
                                    id="code"
                                    autoFocus
                                    required
                                    autoComplete="off"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    aria-invalid={!!error}
                                    aria-describedby={
                                        error ? 'login-error' : undefined
                                    }
                                    value={code}
                                    onChange={(event) =>
                                        setCode(event.target.value)
                                    }
                                    readOnly={processing}
                                />
                            ) : (
                                <InputOTP
                                    id="code"
                                    autoFocus
                                    required
                                    maxLength={OTP_MAX_LENGTH}
                                    minLength={OTP_MAX_LENGTH}
                                    pattern={REGEXP_ONLY_DIGITS}
                                    autoComplete="one-time-code"
                                    aria-invalid={!!error}
                                    aria-describedby={
                                        error ? 'login-error' : undefined
                                    }
                                    value={code}
                                    onChange={setCode}
                                    disabled={processing}
                                >
                                    <InputOTPGroup>
                                        {Array.from(
                                            { length: OTP_MAX_LENGTH },
                                            (_, index) => (
                                                <InputOTPSlot
                                                    key={index}
                                                    index={index}
                                                />
                                            ),
                                        )}
                                    </InputOTPGroup>
                                </InputOTP>
                            )}
                        </div>
                        <AuthSubmitButton
                            processing={action === 'verify'}
                            pendingLabel="Verifying code"
                            data-test="dashboard-verify"
                        >
                            Verify code
                        </AuthSubmitButton>
                        <button
                            type="button"
                            disabled={processing}
                            className="text-sm underline underline-offset-4 disabled:opacity-50"
                            onClick={() => {
                                setRecovery(!recovery);
                                setCode('');
                                setError('');
                            }}
                        >
                            {recovery
                                ? 'Use an authenticator code'
                                : 'Use a recovery code'}
                        </button>
                        <PendingActionButton
                            type="button"
                            variant="outline"
                            processing={action === 'cancel'}
                            disabled={processing && action !== 'cancel'}
                            pendingLabel="Cancelling sign-in"
                            status="Cancelling sign-in"
                            onClick={cancel}
                        >
                            Cancel sign-in
                        </PendingActionButton>
                    </fieldset>
                </form>
            ) : (
                <div className="grid gap-6">
                    <form
                        className="grid gap-6"
                        aria-describedby={error ? 'login-error' : undefined}
                        onSubmit={password}
                    >
                        <fieldset
                            disabled={!supported || processing}
                            className="grid gap-6"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    name="email"
                                    type="email"
                                    required
                                    autoFocus
                                    autoComplete="username"
                                    readOnly={processing}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    autoComplete="current-password"
                                    readOnly={processing}
                                />
                            </div>
                            <AuthSubmitButton
                                processing={action === 'password'}
                                pendingLabel="Signing in"
                                data-test="dashboard-password"
                            >
                                Sign in
                            </AuthSubmitButton>
                        </fieldset>
                    </form>
                    <PendingActionButton
                        type="button"
                        variant="outline"
                        processing={action === 'passkey'}
                        disabled={!supported || processing}
                        pendingLabel="Waiting for passkey"
                        status="Waiting for your passkey"
                        onClick={passkey}
                    >
                        Sign in with a passkey
                    </PendingActionButton>
                    {challenge !== null && (
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={action !== 'passkey'}
                            onClick={cancel}
                        >
                            Cancel passkey sign-in
                        </Button>
                    )}
                </div>
            )}
        </>
    );
}

DashboardLogin.layout = {
    title: 'Sign in to Dashboard',
    description: 'Sign in separately to manage your restaurants.',
};
