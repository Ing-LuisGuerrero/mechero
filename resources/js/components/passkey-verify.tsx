import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';

type Props = {
    routes?: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    label?: string;
    loadingLabel?: string;
    separator?: string;
};

export default function PasskeyVerify({
    routes,
    label = 'Sign in with a passkey',
    loadingLabel = 'Verifying passkey',
    separator,
}: Props = {}) {
    const { verify, isLoading, error, isSupported } = usePasskeyVerify({
        ...(routes && {
            routes: {
                options: routes.options.url,
                submit: routes.submit.url,
            },
        }),
        onSuccess: (response) => {
            router.visit(response.redirect ?? '/settings/teams');
        },
    });

    if (!isSupported) {
        return null;
    }

    return (
        <>
            <div className="grid gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11 w-full"
                    onClick={verify}
                    disabled={isLoading}
                    aria-label={label}
                >
                    {isLoading ? (
                        <Spinner
                            aria-hidden="true"
                            className="motion-reduce:animate-none"
                        />
                    ) : (
                        <KeyRound className="h-4 w-4" />
                    )}
                    {isLoading ? loadingLabel : label}
                </Button>
                <span role="status" className="sr-only">
                    {isLoading ? loadingLabel : ''}
                </span>
                {error && (
                    <InputError
                        role="alert"
                        message={error}
                        className="text-center"
                    />
                )}
            </div>

            <div className="flex items-center gap-3 text-xs text-muted-foreground">
                <Separator className="min-w-0 flex-1" />
                {separator ?? 'Or continue with email'}
                <Separator className="min-w-0 flex-1" />
            </div>
        </>
    );
}
