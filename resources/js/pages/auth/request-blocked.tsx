import { Head } from '@inertiajs/react';
import { LockKeyhole } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { restaurants } from '@/routes';

type Props = { secureUrl: string | null };

export default function RequestBlocked({ secureUrl }: Props) {
    return (
        <>
            <Head
                title={
                    secureUrl ? 'Secure connection required' : 'Request blocked'
                }
            />
            <Button asChild className="min-h-11 w-full">
                {secureUrl ? (
                    <a href={secureUrl}>
                        <LockKeyhole /> Continue with HTTPS
                    </a>
                ) : (
                    <a href={restaurants.url()}>Return to Dashboard</a>
                )}
            </Button>
        </>
    );
}

RequestBlocked.layout = ({ secureUrl }: Props) =>
    secureUrl
        ? {
              title: 'Secure connection required',
              description:
                  'Switch to HTTPS to protect your sign-in details and restaurant data.',
          }
        : {
              title: 'We couldn’t verify your request',
              description:
                  'Nothing was saved. Return to Dashboard and try again.',
          };
