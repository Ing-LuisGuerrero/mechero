import { Head } from '@inertiajs/react';
import { LockKeyhole } from 'lucide-react';
import { Button } from '@/components/ui/button';

export default function SecureLoginLink({
    destination,
}: {
    destination: string;
}) {
    const secureUrl = new URL(destination, location.origin);
    secureUrl.protocol = 'https:';
    return (
        <>
            <Head title="Secure connection required" />
            <p role="alert">
                Open Mechero over HTTPS to sign in securely. For local
                development, you can also use localhost.
            </p>
            <Button asChild className="min-h-11 w-full">
                <a href={secureUrl.href}>
                    <LockKeyhole /> Continue with HTTPS
                </a>
            </Button>
        </>
    );
}
