import { Form, Head, Link } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useState } from 'react';
import ConfirmAccount from '@/components/confirm-account';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { update } from '@/routes/service-pin';
import { index } from '@/routes/teams';

export default function ServicePin({
    restaurant,
    review,
    requiresMfa,
}: {
    restaurant: { slug: string; name: string };
    review: { attempt: string; revision: string; replacing: boolean };
    requiresMfa: boolean;
}) {
    const [recovery, setRecovery] = useState(false);
    const title = review.replacing
        ? 'Replace your Service PIN'
        : 'Set your Service PIN';
    return (
        <section className="space-y-6 rounded-xl border bg-card p-5 sm:p-6">
            <Head title={title} />
            <header className="space-y-2">
                <Link
                    className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
                    href={index()}
                >
                    <ChevronLeft className="size-4" />
                    Teams
                </Link>
                <h1 className="text-2xl font-semibold tracking-tight">
                    {title}
                </h1>
                <p className="text-sm text-muted-foreground">
                    Use this PIN on shared terminals at{' '}
                    <strong className="wrap-anywhere text-foreground">
                        {restaurant.name}
                    </strong>{' '}
                    only.{' '}
                    {review.replacing &&
                        'You don’t need your old PIN. Saving signs you out of shared terminals at this restaurant.'}
                </p>
            </header>
            <Form
                {...update.form(restaurant.slug)}
                resetOnError
                resetOnSuccess
                className="space-y-6"
            >
                {({ errors, processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="attempt"
                            value={review.attempt}
                        />
                        <input
                            type="hidden"
                            name="revision"
                            value={review.revision}
                        />
                        <div className="space-y-2">
                            <div className="grid gap-4 sm:grid-cols-2">
                                {[
                                    'service_pin',
                                    'service_pin_confirmation',
                                ].map((field, i) => (
                                    <div key={field} className="space-y-2">
                                        <Label htmlFor={field}>
                                            {i ? 'Confirm new PIN' : 'New PIN'}
                                        </Label>
                                        <Input
                                            type="password"
                                            className="h-11 tracking-widest"
                                            id={field}
                                            name={field}
                                            inputMode="numeric"
                                            pattern="[0-9]{6}"
                                            maxLength={6}
                                            required
                                            readOnly={processing}
                                            autoComplete="off"
                                            aria-describedby="pin-rules"
                                        />
                                    </div>
                                ))}
                            </div>
                            <p
                                id="pin-rules"
                                className="text-sm text-muted-foreground"
                            >
                                Choose six digits. Avoid six identical digits or
                                a straight sequence like 123456.
                            </p>
                        </div>
                        <ConfirmAccount
                            requiresMfa={requiresMfa}
                            processing={processing}
                            recovery={recovery}
                            setRecovery={setRecovery}
                        />
                        {Object.values(errors)[0] && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {Object.values(errors)[0]}
                            </p>
                        )}
                        <div className="flex items-center justify-end gap-3">
                            <Button
                                variant="outline"
                                asChild
                                disabled={processing}
                            >
                                <Link href={index()} disabled={processing}>
                                    Cancel
                                </Link>
                            </Button>
                            <SaveButton
                                processing={processing}
                                data-test="save-service-pin"
                            />
                        </div>
                    </>
                )}
            </Form>
        </section>
    );
}
