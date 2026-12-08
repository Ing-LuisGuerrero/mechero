import type { ComponentProps } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

export default function PendingActionButton({
    processing,
    pendingLabel,
    status,
    disabled,
    className,
    children,
    ...props
}: Pick<
    ComponentProps<typeof Button>,
    | 'variant'
    | 'type'
    | 'form'
    | 'onClick'
    | 'disabled'
    | 'className'
    | 'aria-describedby'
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
                className={cn(
                    'min-w-36',
                    processing && 'disabled:opacity-100',
                    className,
                )}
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
