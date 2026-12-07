import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export default function AuthSubmitButton({
    processing,
    pendingLabel,
    children,
    ...props
}: {
    processing: boolean;
    pendingLabel: string;
    children: string;
    'data-test': string;
}) {
    return (
        <>
            <Button
                {...props}
                type="submit"
                disabled={processing}
                aria-label={children}
                className="h-11 w-full disabled:opacity-100"
            >
                {processing ? pendingLabel : children}
                {processing && (
                    <Spinner
                        aria-hidden="true"
                        className="motion-reduce:animate-none"
                    />
                )}
            </Button>
            <span className="sr-only" role="status">
                {processing ? pendingLabel : ''}
            </span>
        </>
    );
}
