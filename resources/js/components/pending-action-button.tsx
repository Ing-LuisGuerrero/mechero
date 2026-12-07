import type { ComponentProps } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export default function PendingActionButton({
    processing,
    pendingLabel,
    status,
    disabled,
    children,
    ...props
}: Pick<
    ComponentProps<typeof Button>,
    'variant' | 'type' | 'onClick' | 'disabled'
> & {
    processing: boolean;
    pendingLabel: string;
    status: string;
    children: string;
}) {
    return (
        <>
            <Button
                {...props}
                disabled={processing || disabled}
                aria-label={children}
                className={
                    processing ? 'min-w-36 disabled:opacity-100' : 'min-w-36'
                }
            >
                {processing ? pendingLabel : children}
                {processing && (
                    <Spinner
                        aria-hidden="true"
                        className="motion-reduce:animate-none"
                    />
                )}
            </Button>
            <span role="status" className="sr-only">
                {processing ? status : ''}
            </span>
        </>
    );
}
