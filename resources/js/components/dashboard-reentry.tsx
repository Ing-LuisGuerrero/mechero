import { Form } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { accountLoggedOut } from '@/lib/browser-mode';
import { login, logout } from '@/routes';

export default function DashboardReentry({
    slug,
    pairing,
}: {
    slug: string;
    pairing?: string;
}) {
    function restart() {
        accountLoggedOut();
        const query = pairing
            ? { dashboard: 1 }
            : { dashboard: 1, restaurant: slug };
        window.location.replace(login.url({ query }) + (pairing ?? ''));
    }

    return (
        <Form {...logout.form()} onSuccess={restart} className="space-y-2">
            {({ processing }) => (
                <>
                    <p className="text-sm text-muted-foreground">
                        Your Dashboard access changed. Sign in again to open
                        this restaurant.
                    </p>
                    <Button type="submit" size="sm" disabled={processing}>
                        Log out and sign in again
                    </Button>
                </>
            )}
        </Form>
    );
}
