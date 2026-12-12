import { Form, Head, Link, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useState } from 'react';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { employees } from '@/routes';
import { store } from '@/routes/deactivation';
import { index, leave } from '@/routes/teams';
import { store as endEmployment } from '@/routes/termination';

type Employee = {
    membership: number;
    name: string;
    status: 'active' | 'inactive';
    pending: number;
    reactivation: boolean;
    attempt: string;
    revision: string;
};

export default function EmploymentChange({
    employee,
    restaurant,
    terminate = !!restaurant,
    requiresMfa,
}: {
    employee: Employee;
    restaurant?: { slug: string; name: string };
    terminate?: boolean;
    requiresMfa: boolean;
}) {
    const { currentTeam, dashboard, errors } = usePage().props;
    const back = restaurant ? index() : employees(currentTeam!.slug);
    const [recovery, setRecovery] = useState(false);
    const action = terminate ? endEmployment : store;
    const label = restaurant
        ? 'Leave restaurant'
        : terminate
          ? 'Terminate employment'
          : 'Deactivate employee';
    return (
        <section
            className={
                restaurant
                    ? 'space-y-5 rounded-xl border bg-card p-5 sm:p-6'
                    : 'w-full max-w-3xl space-y-6 p-6 md:p-10'
            }
        >
            <Head title={label} />
            <Link
                className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"
                href={back}
            >
                <ChevronLeft className="size-4" />{' '}
                {restaurant ? 'Teams' : 'Employees'}
            </Link>
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {restaurant ? employee.name : currentTeam!.name} · Employee
                    #{employee.membership}
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">
                    {restaurant
                        ? 'Leave'
                        : terminate
                          ? 'Terminate employment for'
                          : 'Deactivate'}{' '}
                    {restaurant ? restaurant.name : employee.name}?
                </h1>
            </header>
            <section className="space-y-3 rounded-xl border bg-card p-5 text-sm">
                <h2 className="text-base font-semibold">
                    {employee.status === 'active' ? 'Active' : 'Inactive'} →{' '}
                    {terminate ? 'Terminated' : 'Inactive'}
                </h2>
                {terminate ? (
                    <p>
                        Employment ends immediately at this restaurant only.
                        Roles stay on record but grant no access. Returning
                        requires a new invitation and acceptance.
                    </p>
                ) : (
                    <p>
                        Access ends immediately at this restaurant only. Roles
                        stay on record but grant no access. Reactivation
                        requires a separate review and acceptance.
                    </p>
                )}
                <p>
                    {employee.pending === 0
                        ? 'No pending invitations will be cancelled.'
                        : `${employee.pending} pending ${employee.pending === 1 ? 'invitation' : 'invitations'} authorized by this employee will be cancelled.`}
                </p>
                {employee.reactivation && (
                    <p>The pending reactivation request will be cancelled.</p>
                )}
                <p>
                    {restaurant
                        ? 'We’ll email you and the restaurant owner to confirm your departure.'
                        : 'We’ll queue an email for the employee. It won’t include your note.'}
                </p>
            </section>
            <Form
                key={employee.attempt}
                {...(restaurant
                    ? leave.form(restaurant.slug)
                    : action.form([currentTeam!.slug, employee.membership]))}
                headers={
                    restaurant
                        ? undefined
                        : { 'X-Dashboard-Context': dashboard!.binding }
                }
                className="space-y-5"
            >
                {({ processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="attempt"
                            value={employee.attempt}
                        />
                        <input
                            type="hidden"
                            name="revision"
                            value={employee.revision}
                        />
                        {!restaurant && (
                            <div className="space-y-2">
                                <Label htmlFor="reason">
                                    Private owner note (optional)
                                </Label>
                                <textarea
                                    className="min-h-24 w-full rounded-md border bg-card p-3 text-sm"
                                    id="reason"
                                    name="reason"
                                    maxLength={1000}
                                    autoComplete="off"
                                    aria-describedby="reason-limit"
                                />
                                <p
                                    id="reason-limit"
                                    className="text-sm text-muted-foreground"
                                >
                                    Up to 1,000 characters. Only the restaurant
                                    owner can read this note.
                                </p>
                            </div>
                        )}
                        {terminate && (
                            <fieldset className="space-y-4 border-t pt-4">
                                <legend className="pr-3 font-semibold">
                                    Confirm your identity
                                </legend>
                                <div className="space-y-2">
                                    <Label htmlFor="password">
                                        Your account password
                                    </Label>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        required
                                        autoComplete="current-password"
                                    />
                                </div>
                                {requiresMfa && (
                                    <div className="space-y-2">
                                        <Label htmlFor="factor">
                                            {recovery
                                                ? 'Recovery code'
                                                : 'Authenticator code'}
                                        </Label>
                                        <Input
                                            key={recovery ? 'recovery' : 'code'}
                                            id="factor"
                                            required
                                            name={
                                                recovery
                                                    ? 'recovery_code'
                                                    : 'code'
                                            }
                                            autoComplete="one-time-code"
                                            inputMode={
                                                recovery ? 'text' : 'numeric'
                                            }
                                            maxLength={recovery ? 255 : 6}
                                            pattern={
                                                recovery
                                                    ? undefined
                                                    : '[0-9]{6}'
                                            }
                                        />
                                        <button
                                            type="button"
                                            className="text-sm underline underline-offset-4"
                                            onClick={() =>
                                                setRecovery(!recovery)
                                            }
                                        >
                                            {recovery
                                                ? 'Use an authenticator code'
                                                : 'Use a recovery code'}
                                        </button>
                                    </div>
                                )}
                            </fieldset>
                        )}
                        {Object.values(errors)[0] && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {Object.values(errors)[0]}
                            </p>
                        )}
                        <div className="flex flex-wrap gap-3">
                            <Button asChild variant="outline">
                                <Link href={back}>Cancel</Link>
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                name="confirmed"
                                value="yes"
                                disabled={processing}
                            >
                                {processing ? 'Saving…' : label}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </section>
    );
}
