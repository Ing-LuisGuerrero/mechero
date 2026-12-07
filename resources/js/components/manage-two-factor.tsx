import { Form } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import PendingActionButton from '@/components/pending-action-button';
import { Badge } from '@/components/ui/badge';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Button } from '@/components/ui/button';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

export default function ManageTwoFactor(props: Props) {
    const requiresConfirmation = props.requiresConfirmation ?? false;
    const twoFactorEnabled = props.twoFactorEnabled ?? false;

    const {
        qrCodeSvg,
        hasSetupData,
        manualSetupKey,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        errors,
    } = useTwoFactorAuth();
    const [showSetupModal, setShowSetupModal] = useState<boolean>(false);
    const prevTwoFactorEnabled = useRef(twoFactorEnabled);

    useEffect(() => {
        if (prevTwoFactorEnabled.current && !twoFactorEnabled) {
            clearTwoFactorAuthData();
        }

        prevTwoFactorEnabled.current = twoFactorEnabled;
    }, [twoFactorEnabled, clearTwoFactorAuthData]);

    if (!(props.canManageTwoFactor ?? false)) {
        return null;
    }

    return (
        <section
            aria-labelledby="two-factor-heading"
            className="space-y-4 rounded-xl border bg-card p-5 sm:p-6"
        >
            <header className="space-y-1">
                <div className="flex flex-wrap items-center gap-2">
                    <h2
                        id="two-factor-heading"
                        className="text-base font-medium"
                    >
                        Two-factor authentication
                    </h2>
                    <Badge variant="secondary">
                        {twoFactorEnabled ? 'Enabled' : 'Not enabled'}
                    </Badge>
                </div>
                <p className="text-sm text-muted-foreground">
                    {twoFactorEnabled
                        ? 'Use the code from your authenticator app when you sign in.'
                        : 'Add an authenticator code as a second step when you sign in.'}
                </p>
            </header>
            {twoFactorEnabled ? (
                <div className="space-y-4">
                    <Form {...disable.form()}>
                        {({ processing }) => (
                            <PendingActionButton
                                variant="destructive"
                                type="submit"
                                processing={processing}
                                pendingLabel="Disabling"
                                status="Disabling two-factor authentication."
                            >
                                Disable 2FA
                            </PendingActionButton>
                        )}
                    </Form>
                    <TwoFactorRecoveryCodes
                        recoveryCodesList={recoveryCodesList}
                        fetchRecoveryCodes={fetchRecoveryCodes}
                        errors={errors}
                    />
                </div>
            ) : hasSetupData ? (
                <Button
                    variant="outline"
                    onClick={() => setShowSetupModal(true)}
                >
                    <ShieldCheck />
                    Continue setup
                </Button>
            ) : (
                <Form
                    {...enable.form()}
                    onSuccess={() => setShowSetupModal(true)}
                >
                    {({ processing }) => (
                        <PendingActionButton
                            variant="outline"
                            type="submit"
                            processing={processing}
                            pendingLabel="Enabling"
                            status="Starting two-factor setup."
                        >
                            Enable 2FA
                        </PendingActionButton>
                    )}
                </Form>
            )}

            <TwoFactorSetupModal
                isOpen={showSetupModal}
                onClose={() => setShowSetupModal(false)}
                requiresConfirmation={requiresConfirmation}
                twoFactorEnabled={twoFactorEnabled}
                qrCodeSvg={qrCodeSvg}
                manualSetupKey={manualSetupKey}
                clearSetupData={clearSetupData}
                fetchSetupData={fetchSetupData}
                errors={errors}
            />
        </section>
    );
}
