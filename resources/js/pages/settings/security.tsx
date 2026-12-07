import { Form, Head } from '@inertiajs/react';
import { useRef } from 'react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import SaveButton from '@/components/save-button';
import { Label } from '@/components/ui/label';
import { edit } from '@/routes/security';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';
import ManageTwoFactor from '@/components/manage-two-factor';

// oxfmt-ignore
type Props = {
    passwordRules: string;
} & ManagePasskeysProps &
    ManageTwoFactorProps;

export default function Security(props: Props) {
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    return (
        <>
            <Head title="Security settings" />

            <div className="space-y-4">
                <header className="space-y-1">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Security
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Manage how you sign in to your account.
                    </p>
                </header>
                <section
                    aria-labelledby="password-heading"
                    className="space-y-6 rounded-xl border bg-card p-5 sm:p-6"
                >
                    <h2 id="password-heading" className="text-base font-medium">
                        Update password
                    </h2>

                    <Form
                        {...SecurityController.update.form()}
                        options={{
                            preserveScroll: true,
                        }}
                        resetOnError={[
                            'password',
                            'password_confirmation',
                            'current_password',
                        ]}
                        resetOnSuccess
                        setDefaultsOnSuccess
                        onError={(errors) => {
                            if (errors.password) {
                                passwordInput.current?.focus();
                            }

                            if (errors.current_password) {
                                currentPasswordInput.current?.focus();
                            }
                        }}
                        className="space-y-6"
                    >
                        {({ errors, processing, wasSuccessful, isDirty }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="current_password">
                                        Current password
                                    </Label>

                                    <PasswordInput
                                        id="current_password"
                                        ref={currentPasswordInput}
                                        name="current_password"
                                        readOnly={processing}
                                        className="h-11"
                                        aria-invalid={!!errors.current_password}
                                        aria-describedby={
                                            errors.current_password
                                                ? 'current-password-error'
                                                : undefined
                                        }
                                        autoComplete="current-password"
                                    />

                                    <InputError
                                        id="current-password-error"
                                        message={errors.current_password}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password">
                                        New password
                                    </Label>

                                    <PasswordInput
                                        id="password"
                                        ref={passwordInput}
                                        name="password"
                                        readOnly={processing}
                                        className="h-11"
                                        aria-invalid={!!errors.password}
                                        aria-describedby={
                                            errors.password
                                                ? 'password-error'
                                                : undefined
                                        }
                                        autoComplete="new-password"
                                        passwordrules={props.passwordRules}
                                    />

                                    <InputError
                                        id="password-error"
                                        message={errors.password}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password_confirmation">
                                        Confirm new password
                                    </Label>

                                    <PasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        readOnly={processing}
                                        className="h-11"
                                        aria-invalid={
                                            !!errors.password_confirmation
                                        }
                                        aria-describedby={
                                            errors.password_confirmation
                                                ? 'confirmation-error'
                                                : undefined
                                        }
                                        autoComplete="new-password"
                                        passwordrules={props.passwordRules}
                                    />

                                    <InputError
                                        id="confirmation-error"
                                        message={errors.password_confirmation}
                                    />
                                </div>

                                <div className="flex flex-wrap items-center gap-3 border-t pt-4">
                                    <SaveButton
                                        processing={processing}
                                        successMessage={
                                            wasSuccessful && !isDirty
                                                ? 'Password updated.'
                                                : undefined
                                        }
                                        data-test="update-password-button"
                                    />
                                </div>
                            </>
                        )}
                    </Form>
                </section>

                <ManageTwoFactor
                    canManageTwoFactor={props.canManageTwoFactor}
                    requiresConfirmation={props.requiresConfirmation}
                    twoFactorEnabled={props.twoFactorEnabled}
                />

                <ManagePasskeys
                    canManagePasskeys={props.canManagePasskeys}
                    passkeys={props.passkeys}
                />
            </div>
        </>
    );
}

Security.layout = {
    breadcrumbs: [
        {
            title: 'Security settings',
            href: edit(),
        },
    ],
};
