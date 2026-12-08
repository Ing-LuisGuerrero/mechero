import { Check } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export default function SaveButton({
    processing,
    disabled,
    successMessage,
    ...props
}: {
    processing: boolean;
    disabled?: boolean;
    successMessage?: string;
    'data-test': string;
}) {
    return (
        <>
            <Button
                {...props}
                type="submit"
                aria-label="Save"
                disabled={processing || disabled}
                className="min-w-24 disabled:opacity-100"
            >
                {processing ? 'Saving' : 'Save'}
                {processing && (
                    <Spinner
                        aria-hidden="true"
                        className="motion-reduce:animate-none"
                    />
                )}
            </Button>
            <span
                aria-live="polite"
                aria-atomic="true"
                className="inline-flex items-center gap-1.5 text-sm text-muted-foreground"
            >
                {processing ? (
                    <span className="sr-only">Saving</span>
                ) : successMessage ? (
                    <>
                        <Check aria-hidden="true" className="size-4 shrink-0" />
                        {successMessage}
                    </>
                ) : null}
            </span>
        </>
    );
}
