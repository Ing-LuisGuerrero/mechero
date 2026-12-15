import { Head, router, usePage } from '@inertiajs/react';
import { Mail, MailPlus } from 'lucide-react';
import { useRef, useState } from 'react';
import PendingActionButton from '@/components/pending-action-button';
import {
    PermissionList,
    templateNames,
    type Role,
} from '@/components/role-details';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { randomUuid } from '@/lib/uuid';
import { cancel, replace, resend, store } from '@/routes/employee-invitations';

type Offer = {
    id: number;
    email: string;
    role: Pick<Role, 'id' | 'name'>;
    expires_at: string;
    status: string;
    needsReplacement: boolean;
    revision: number;
};

type Props = {
    offers: Offer[] | null;
    choices: Role[];
    issueRoles: number[] | null;
    manageRoles: number[] | null;
};

const deadline = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'long',
});

function RoleForm({
    offer,
    choices,
    busy,
    saving,
    onSave,
    close,
}: {
    offer?: Offer;
    choices: Role[];
    busy: boolean;
    saving: boolean;
    onSave: (role: number, email: string) => void;
    close?: () => void;
}) {
    const [email, setEmail] = useState('');
    const [selected, setSelected] = useState('');
    const role = choices.find((item) => String(item.id) === selected);
    const field = `role-${offer?.id ?? 'new'}`;
    return (
        <form
            className="space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                if (role && !busy) onSave(role.id, email);
            }}
        >
            <div className="flex flex-wrap gap-4">
                {!offer && (
                    <div className="grid min-w-0 flex-[1_1_15rem] gap-2">
                        <Label htmlFor="email">Email address</Label>
                        <Input
                            id="email"
                            required
                            type="email"
                            maxLength={255}
                            autoComplete="off"
                            placeholder="name@example.com"
                            value={email}
                            disabled={busy}
                            onChange={(e) => setEmail(e.target.value)}
                        />
                    </div>
                )}
                <div className="grid min-w-0 flex-[1_1_15rem] gap-2">
                    <Label htmlFor={field}>
                        {offer ? 'Replacement role' : 'Initial role'}
                    </Label>
                    <Select
                        value={selected}
                        onValueChange={setSelected}
                        disabled={busy}
                    >
                        <SelectTrigger id={field} className="w-full min-w-0">
                            <SelectValue placeholder="Choose a role" />
                        </SelectTrigger>
                        <SelectContent
                            avoidCollisions
                            collisionPadding={12}
                            className="max-w-[calc(100vw-1.5rem)]"
                        >
                            {choices.map((item) => (
                                <SelectItem
                                    key={item.id}
                                    value={String(item.id)}
                                    className="wrap-anywhere whitespace-normal"
                                >
                                    {item.name} #{item.id}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>
            {role && (
                <div className="space-y-2">
                    <p className="text-sm font-medium">
                        {templateNames[role.template]}
                    </p>
                    <PermissionList role={role} />
                </div>
            )}
            {offer && (
                <p className="text-sm text-muted-foreground">
                    The recipient must review the new role. The deadline stays
                    the same.
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <PendingActionButton
                    type="submit"
                    disabled={!role || busy}
                    processing={saving}
                    pendingLabel="Saving…"
                    status="Saving invitation"
                >
                    {offer ? 'Save role' : 'Create invitation'}
                </PendingActionButton>
                {close && (
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy}
                        onClick={close}
                    >
                        Discard changes
                    </Button>
                )}
            </div>
        </form>
    );
}

export default function EmployeeInvitations({
    offers,
    choices,
    issueRoles,
    manageRoles,
}: Props) {
    const {
        props: { currentTeam, dashboard, errors },
        flash,
    } = usePage();
    const slug = currentTeam!.slug;
    const [editing, setEditing] = useState<number | null>(null);
    const [pending, setPending] = useState<string | null>(null);
    const busy = pending !== null;
    const attempt = useRef<{ key: string; id: string } | null>(null);
    const error = Object.values(errors)[0];
    const feedback = flash.invitation;

    function submit(
        action: ReturnType<
            typeof store | typeof replace | typeof cancel | typeof resend
        >,
        data: Record<string, string | number>,
    ) {
        if (busy) return;
        const key = JSON.stringify([action, data]);
        if (attempt.current?.key !== key)
            attempt.current = { key, id: randomUuid() };
        router.visit(action, {
            data: { ...data, attempt: attempt.current.id },
            headers: { 'X-Dashboard-Context': dashboard!.binding },
            preserveState: action.url === store.url(slug) ? 'errors' : false,
            onStart: () => setPending(action.url),
            onFinish: () => setPending(null),
        });
    }

    return (
        <main className="w-full max-w-4xl space-y-6 p-6 md:p-10">
            <Head title="Invitations" />
            <header className="space-y-2 wrap-anywhere">
                <p className="text-sm font-medium text-muted-foreground">
                    {currentTeam!.name}
                </p>
                <h1 className="text-3xl font-semibold tracking-tight">
                    Invitations
                </h1>
                <p className="text-sm text-muted-foreground">
                    {dashboard!.readOnly
                        ? 'This restaurant is read-only.'
                        : 'Invitations expire after three days. Access starts only after acceptance.'}
                </p>
            </header>
            {error ? (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            ) : (
                typeof feedback === 'string' && (
                    <p role="status" className="text-sm font-medium">
                        {feedback}
                    </p>
                )
            )}
            {(issueRoles || manageRoles) && (
                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                    <Mail className="size-4 shrink-0" />
                    Creating or resending an invitation queues an email. The
                    deadline stays the same even if delivery is delayed.
                </p>
            )}
            {issueRoles && (
                <section className="space-y-4 rounded-xl border bg-card p-5">
                    <h2 className="flex items-center gap-2 text-lg font-semibold">
                        <MailPlus className="size-5" />
                        Invite an employee
                    </h2>
                    {issueRoles.length ? (
                        <RoleForm
                            choices={choices.filter((role) =>
                                issueRoles.includes(role.id),
                            )}
                            busy={busy}
                            saving={pending === store.url(slug)}
                            onSave={(role, email) =>
                                submit(store(slug), { role, email })
                            }
                        />
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No roles are available to invite employees. The
                            owner can create roles or update your delegation
                            list.
                        </p>
                    )}
                </section>
            )}
            {offers && (
                <section className="space-y-3">
                    <h2 className="text-lg font-semibold">
                        Invitation history
                    </h2>
                    <div className="divide-y rounded-xl border bg-card">
                        {!offers.length && (
                            <p className="p-5 text-sm text-muted-foreground">
                                No invitations yet.
                            </p>
                        )}
                        {offers.map((offer) => {
                            const args: [string, number] = [slug, offer.id];
                            const revision = offer.revision;
                            const alternatives = choices.filter(
                                (role) =>
                                    role.id !== offer.role.id &&
                                    manageRoles?.includes(role.id),
                            );
                            return (
                                <article
                                    key={offer.id}
                                    className="space-y-3 p-5 wrap-anywhere"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <h3 className="font-medium">
                                            {offer.email}
                                        </h3>
                                        <Badge
                                            variant={
                                                offer.status === 'pending'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                            className="capitalize"
                                        >
                                            {offer.status}
                                        </Badge>
                                    </div>
                                    <div className="space-y-1 text-sm">
                                        <p>
                                            {offer.role.name} #{offer.role.id}
                                        </p>
                                        {offer.needsReplacement && (
                                            <p className="font-medium text-destructive">
                                                A branch closed after this role
                                                was offered. The recipient needs
                                                a different role before they can
                                                accept.
                                            </p>
                                        )}
                                        <p className="text-muted-foreground">
                                            Deadline:{' '}
                                            <time dateTime={offer.expires_at}>
                                                {deadline.format(
                                                    new Date(offer.expires_at),
                                                )}
                                            </time>
                                        </p>
                                    </div>
                                    {offer.status === 'pending' &&
                                        manageRoles &&
                                        (editing === offer.id ? (
                                            <RoleForm
                                                offer={offer}
                                                choices={alternatives}
                                                busy={busy}
                                                saving={
                                                    pending ===
                                                    replace.url(args)
                                                }
                                                close={() => setEditing(null)}
                                                onSave={(role) =>
                                                    submit(replace(args), {
                                                        revision,
                                                        role,
                                                    })
                                                }
                                            />
                                        ) : (
                                            <div className="flex flex-wrap gap-2">
                                                {manageRoles.includes(
                                                    offer.role.id,
                                                ) && (
                                                    <Button
                                                        variant="outline"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            submit(
                                                                resend(args),
                                                                { revision },
                                                            )
                                                        }
                                                    >
                                                        Resend
                                                    </Button>
                                                )}
                                                {alternatives.length > 0 && (
                                                    <Button
                                                        variant="outline"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            setEditing(offer.id)
                                                        }
                                                    >
                                                        Change role
                                                    </Button>
                                                )}
                                                <Button
                                                    variant="ghost"
                                                    className="text-destructive"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        submit(cancel(args), {
                                                            revision,
                                                        })
                                                    }
                                                >
                                                    Cancel invitation
                                                </Button>
                                            </div>
                                        ))}
                                </article>
                            );
                        })}
                    </div>
                </section>
            )}
        </main>
    );
}
