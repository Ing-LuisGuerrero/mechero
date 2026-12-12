import PasswordInput from '@/components/password-input';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export default function ConfirmAccount({
    requiresMfa,
    processing,
    recovery,
    setRecovery,
}: {
    requiresMfa: boolean;
    processing: boolean;
    recovery: boolean;
    setRecovery: (value: boolean) => void;
}) {
    return (
        <fieldset disabled={processing} className="space-y-4 border-t pt-4">
            <legend className="pr-3 font-semibold">
                Confirm your identity
            </legend>
            <div className="space-y-2">
                <Label htmlFor="password">Your account password</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    autoComplete="current-password"
                />
            </div>
            {requiresMfa && (
                <div className="space-y-2">
                    <Label htmlFor="factor">
                        {recovery ? 'Recovery code' : 'Authenticator code'}
                    </Label>
                    <Input
                        key={recovery ? 'recovery' : 'code'}
                        id="factor"
                        required
                        name={recovery ? 'recovery_code' : 'code'}
                        autoComplete="one-time-code"
                        inputMode={recovery ? 'text' : 'numeric'}
                        maxLength={recovery ? 255 : 6}
                        pattern={recovery ? undefined : '[0-9]{6}'}
                    />
                    <button
                        type="button"
                        className="text-sm underline underline-offset-4"
                        onClick={() => setRecovery(!recovery)}
                    >
                        {recovery
                            ? 'Use an authenticator code'
                            : 'Use a recovery code'}
                    </button>
                </div>
            )}
        </fieldset>
    );
}
