import type { ComponentProps } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export default function InvitationActionButton({
    processing,
    pendingLabel,
    children,
    ...props
}: Pick<ComponentProps<typeof Button>, 'variant' | 'type' | 'onClick'> & {
    processing: boolean;
    pendingLabel: string;
    children: string;
}) {
    return (
        <>
            <Button
                {...props}
                disabled={processing}
                aria-label={children}
                className="min-w-36 disabled:opacity-100"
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
                {processing ? `${pendingLabel} invitation` : ''}
            </span>
        </>
    );
}
