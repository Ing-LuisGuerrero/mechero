import { Check } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

export default function SaveButton({
    processing,
    disabled,
    draft = false,
    successMessage,
    ...props
}: {
    processing: boolean;
    disabled?: boolean;
    form?: string;
    draft?: boolean;
    successMessage?: string;
    'data-test': string;
}) {
    const label = draft ? 'Save draft' : 'Save';
    return (
        <>
            <Button
                {...props}
                type="submit"
                aria-label={label}
                disabled={processing || disabled}
                className={cn(
                    'disabled:opacity-100',
                    draft ? 'min-w-36' : 'min-w-24',
                )}
            >
                {processing ? 'Saving' : label}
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
                className={cn(
                    'inline-flex items-center gap-1.5 text-sm text-muted-foreground',
                    draft && !successMessage && 'sr-only',
                )}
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
