import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

export default function SaveButton({
    processing,
    ...props
}: {
    processing: boolean;
    'data-test': string;
}) {
    return (
        <>
            <Button
                {...props}
                type="submit"
                aria-label="Save"
                disabled={processing}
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
            <span className="sr-only" role="status">
                {processing ? 'Saving' : ''}
            </span>
        </>
    );
}
