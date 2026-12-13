import { Form, Head } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { useState } from 'react';
import AuthSubmitButton from '@/components/auth-submit-button';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { store } from '@/routes/two-factor/login';
import type { QueryParams } from '@/wayfinder';

export default function TwoFactorChallenge({
    attempt,
    loginQuery,
}: {
    attempt: string;
    loginQuery: QueryParams;
}) {
    const [recovery, setRecovery] = useState(false);
    const [code, setCode] = useState('');
    const field = recovery ? 'recovery_code' : 'code';

    return (
        <>
            <Head title="Two-factor authentication" />
            <Form
                {...store.form({ query: loginQuery })}
                className="grid gap-6"
                resetOnError
                onError={() => setCode('')}
            >
                {({ errors, processing, clearErrors }) => (
                    <>
                        <input type="hidden" name="attempt" value={attempt} />
                        <div className="grid gap-2">
                            <Label htmlFor={field}>
                                {recovery
                                    ? 'Recovery code'
                                    : 'Authenticator code'}
                            </Label>
                            <p
                                id="code-hint"
                                className="text-sm text-muted-foreground"
                            >
                                {recovery
                                    ? 'Enter one of your unused recovery codes.'
                                    : `Enter the ${OTP_MAX_LENGTH}-digit code from your authenticator app.`}
                            </p>
                            {recovery ? (
                                <Input
                                    id={field}
                                    name={field}
                                    type="text"
                                    autoComplete="off"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    required
                                    autoFocus
                                    disabled={processing}
                                    aria-invalid={!!errors[field]}
                                    aria-describedby={
                                        errors[field]
                                            ? 'code-hint code-error'
                                            : 'code-hint'
                                    }
                                />
                            ) : (
                                <InputOTP
                                    id={field}
                                    name={field}
                                    value={code}
                                    onChange={setCode}
                                    maxLength={OTP_MAX_LENGTH}
                                    minLength={OTP_MAX_LENGTH}
                                    pattern={REGEXP_ONLY_DIGITS}
                                    autoComplete="one-time-code"
                                    required
                                    autoFocus
                                    disabled={processing}
                                    aria-invalid={!!errors[field]}
                                    aria-describedby={
                                        errors[field]
                                            ? 'code-hint code-error'
                                            : 'code-hint'
                                    }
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
                            <InputError
                                id="code-error"
                                role="alert"
                                message={errors[field]}
                            />
                        </div>
                        <AuthSubmitButton
                            processing={processing}
                            pendingLabel={
                                recovery
                                    ? 'Verifying recovery code'
                                    : 'Verifying code'
                            }
                            data-test="two-factor-submit"
                        >
                            Verify code
                        </AuthSubmitButton>
                        <button
                            type="button"
                            disabled={processing}
                            className="justify-self-center rounded-sm text-sm underline underline-offset-4 focus-visible:outline-ring disabled:opacity-50"
                            onClick={() => {
                                clearErrors();
                                setCode('');
                                setRecovery(!recovery);
                            }}
                        >
                            {recovery
                                ? 'Use an authenticator code'
                                : 'Use a recovery code'}
                        </button>
                    </>
                )}
            </Form>
        </>
    );
}

TwoFactorChallenge.layout = {
    title: 'Two-factor authentication',
    description: 'Verify your identity to finish signing in.',
};
