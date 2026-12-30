import { router, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import {
    meseroDefaults,
    PermissionList,
    permissions,
    serviceRoleGrants,
    templateNames,
    type Template,
    type Role,
} from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { review, store } from '@/routes/role-creation';

const customService: Template = { template: 'custom_service', permissions: [] };
type Choice = {
    scope: string;
    branches: number[];
    level?: 'allowed' | 'requires_approval';
    stations?: Record<string, string>;
};

type Review = Omit<Role, 'id'> & {
    ticket: string;
    matches: Role[];
    area: { dashboard: boolean; service: boolean };
};

export default function RoleCreation({
    branches,
    templates,
}: {
    branches: { id: number; name: string; stations: Record<string, string> }[];
    templates: Template[];
}) {
    const { currentTeam, dashboard } = usePage().props;
    const key = `role-creation:${dashboard!.binding}`;
    const [retry, setRetry] = useState(() =>
        typeof window === 'undefined' ? null : sessionStorage.getItem(key),
    );
    const [open, setOpen] = useState(false);
    const [selected, setSelected] = useState<Template>();
    const [choices, setChoices] = useState<Record<string, Choice>>({});
    const [name, setName] = useState<string>();
    const [suggestion, setSuggestion] = useState('');
    const [preview, setPreview] = useState<Review>();
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [result, setResult] = useState<{ role: Role; created: boolean }>();
    const scoped = selected?.permissions.some((p) => p.branch_scoped);
    const custom = selected === customService;
    const stations = choices['tickets:view']?.stations ?? {};
    const fields = custom
        ? serviceRoleGrants
        : scoped
          ? (['shared'] as const)
          : [];

    function reset() {
        setOpen(false);
        setSelected(undefined);
        setChoices({});
        setName(undefined);
        setPreview(undefined);
        setError('');
    }

    function choose(key: string, choice?: Choice) {
        const next = { ...choices };
        if (choice) next[key] = choice;
        else delete next[key];
        setChoices(next);
        setSuggestion('');
        setError('');
    }

    function toggleStation(id: string, label: string, checked: boolean) {
        const next = { ...stations };
        if (checked) next[id] = label;
        else delete next[id];
        const ids = branches
            .filter((branch) =>
                Object.keys(branch.stations).some((key) => key in next),
            )
            .map((branch) => branch.id);
        choose(
            'tickets:view',
            ids.length
                ? { scope: 'named_branches', branches: ids, stations: next }
                : undefined,
        );
    }

    async function submit(ticket?: string) {
        setPending(true);
        setError('');
        try {
            if (ticket) sessionStorage.setItem(key, ticket);
            const token = document.cookie.match(
                /(?:^|; )XSRF-TOKEN=([^;]+)/,
            )?.[1];
            const response = await fetch(
                (ticket ? store : review).url(currentTeam!.slug),
                {
                    method: 'POST',
                    redirect: 'error',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
                        'X-Dashboard-Context': dashboard!.binding,
                    },
                    body: JSON.stringify(
                        ticket
                            ? { ticket }
                            : {
                                  template: selected!.template,
                                  ...(custom
                                      ? { grants: choices }
                                      : (choices.shared ?? {
                                            scope: 'restaurant',
                                            branches: [],
                                        })),
                                  name,
                              },
                    ),
                },
            );
            if (response.status >= 500) throw new Error();
            const data = await response.json();
            if (!response.ok) {
                if (response.status !== 422) {
                    window.location.reload();
                    return;
                }
                sessionStorage.removeItem(key);
                setRetry(null);
                setPreview(undefined);
                setError(data.message);
            } else if (ticket) {
                sessionStorage.removeItem(key);
                setRetry(null);
                reset();
                setResult({ role: data, created: true });
                router.reload();
            } else {
                setPreview(data);
            }
        } catch {
            if (ticket) setRetry(ticket);
            else setError('Could not load the review. Try again.');
        } finally {
            setPending(false);
        }
    }

    if (retry)
        return (
            <section className="space-y-3 rounded-xl border bg-card p-5">
                <p role="alert">
                    The creation result is unknown. Retry the same request to
                    finish without creating a duplicate.
                </p>
                <Button disabled={pending} onClick={() => submit(retry)}>
                    Retry creation
                </Button>
            </section>
        );

    if (!open)
        return (
            <div className="space-y-3">
                {result && (
                    <section
                        role="status"
                        className="space-y-2 rounded-xl border bg-card p-5 wrap-anywhere"
                    >
                        <h2 className="font-semibold">
                            {result.created ? 'Role created' : 'Existing role'}{' '}
                            · {result.role.name} #{result.role.id}
                        </h2>
                        <p className="text-sm">
                            {templateNames[result.role.template]} · Read-only
                        </p>
                        <PermissionList role={result.role} />
                    </section>
                )}
                {error && <p role="alert">{error}</p>}
                <Button
                    onClick={() => {
                        setResult(undefined);
                        setError('');
                        setOpen(true);
                    }}
                >
                    <Plus />
                    New role
                </Button>
            </div>
        );

    return (
        <section className="space-y-5 rounded-xl border bg-card p-5 text-sm wrap-anywhere">
            <h2 className="text-lg font-semibold">
                {preview ? 'Review role' : 'New role'} · {currentTeam!.name}
            </h2>
            <fieldset disabled={pending} className="min-w-0 space-y-4">
                {!preview && (
                    <>
                        <fieldset className="flex flex-wrap gap-3">
                            <legend className="mb-2 font-medium">
                                Start from scratch or use a template
                            </legend>
                            {[customService, ...templates].map((t) => (
                                <label
                                    key={t.template}
                                    className="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 has-checked:border-primary has-checked:bg-muted"
                                >
                                    <input
                                        type="radio"
                                        name="template"
                                        checked={
                                            selected?.template === t.template
                                        }
                                        onChange={() => {
                                            setSelected(t);
                                            setChoices({});
                                            setSuggestion('');
                                            setError('');
                                            setName(undefined);
                                        }}
                                    />
                                    {templateNames[t.template]}
                                </label>
                            ))}
                        </fieldset>
                        {selected && !custom && (
                            <PermissionList role={selected} />
                        )}
                        {custom && (
                            <div className="space-y-2">
                                <p className="text-muted-foreground">
                                    Choose permissions independently. Opening a
                                    bill does not grant access to its details.
                                </p>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => {
                                        setChoices(
                                            Object.fromEntries(
                                                meseroDefaults.map((key) => [
                                                    key,
                                                    {
                                                        scope:
                                                            choices[key]
                                                                ?.scope ?? '',
                                                        branches:
                                                            choices[key]
                                                                ?.branches ??
                                                            [],
                                                    },
                                                ]),
                                            ),
                                        );
                                        setName(name || 'Mesero');
                                        setSuggestion('');
                                    }}
                                >
                                    Use Mesero defaults
                                </Button>
                            </div>
                        )}
                        {custom && (
                            <fieldset className="space-y-2">
                                <legend className="font-medium">
                                    View tickets
                                </legend>
                                <p className="text-muted-foreground">
                                    Read only. Select stations by branch. Access
                                    Service is separate.
                                </p>
                                {branches.map((branch) => (
                                    <fieldset
                                        className="rounded-lg border px-3 py-2"
                                        key={branch.id}
                                    >
                                        <legend>{branch.name}</legend>
                                        <div className="flex flex-wrap gap-x-5">
                                            {Object.entries(
                                                branch.stations,
                                            ).map(([id, label]) => (
                                                <label
                                                    key={id}
                                                    className="flex min-h-10 items-center gap-2"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={id in stations}
                                                        onChange={(e) =>
                                                            toggleStation(
                                                                id,
                                                                label,
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                    />
                                                    {label}
                                                </label>
                                            ))}
                                        </div>
                                    </fieldset>
                                ))}
                            </fieldset>
                        )}
                        {fields.map((field) => {
                            const choice = choices[field] ?? {
                                scope: '',
                                branches: [],
                            };
                            const { scope, branches: ids } = choice;
                            function toggle(id: number, checked: boolean) {
                                choose(field, {
                                    ...choice,
                                    branches: checked
                                        ? [...ids, id]
                                        : ids.filter((value) => value !== id),
                                });
                            }
                            return (
                                <fieldset
                                    key={field}
                                    className="min-w-0 space-y-2"
                                >
                                    <legend className="mb-1 font-medium">
                                        {field === 'shared' ? (
                                            'Branch access'
                                        ) : field === 'bills:update-guests' ? (
                                            permissions[field]
                                        ) : (
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="checkbox"
                                                    checked={!!choices[field]}
                                                    onChange={(event) =>
                                                        choose(
                                                            field,
                                                            event.target.checked
                                                                ? {
                                                                      scope: '',
                                                                      branches:
                                                                          [],
                                                                  }
                                                                : undefined,
                                                        )
                                                    }
                                                />
                                                {permissions[field]}
                                            </label>
                                        )}
                                    </legend>
                                    {field === 'bills:update-guests' && (
                                        <div className="flex flex-wrap gap-2">
                                            {(
                                                [
                                                    'denied',
                                                    'requires_approval',
                                                    'allowed',
                                                ] as const
                                            ).map((level) => (
                                                <label
                                                    key={level}
                                                    className="flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border px-3 has-checked:border-primary has-checked:bg-muted"
                                                >
                                                    <input
                                                        type="radio"
                                                        name="guest-execution"
                                                        checked={
                                                            (choices[field]
                                                                ? (choice.level ??
                                                                  'allowed')
                                                                : 'denied') ===
                                                            level
                                                        }
                                                        onChange={() =>
                                                            choose(
                                                                field,
                                                                level ===
                                                                    'denied'
                                                                    ? undefined
                                                                    : {
                                                                          ...choice,
                                                                          level,
                                                                      },
                                                            )
                                                        }
                                                    />
                                                    {
                                                        {
                                                            denied: 'Denied',
                                                            requires_approval:
                                                                'Requires approval',
                                                            allowed: 'Allowed',
                                                        }[level]
                                                    }
                                                </label>
                                            ))}
                                        </div>
                                    )}
                                    {field ===
                                        'bills:approve-guest-updates' && (
                                        <p className="pl-5 text-muted-foreground">
                                            Approves another waiter’s change by
                                            Service PIN. Does not grant guest
                                            edits or Service entry.
                                        </p>
                                    )}
                                    {(!custom || choices[field]) && (
                                        <div className="space-y-2 pl-5">
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="radio"
                                                    name={field}
                                                    checked={
                                                        scope ===
                                                        'named_branches'
                                                    }
                                                    disabled={!branches.length}
                                                    onChange={() =>
                                                        choose(field, {
                                                            ...choice,
                                                            scope: 'named_branches',
                                                            branches: [],
                                                        })
                                                    }
                                                />
                                                Selected branches
                                            </label>
                                            {!branches.length && (
                                                <p className="text-muted-foreground">
                                                    No individual branches are
                                                    available.
                                                </p>
                                            )}
                                            {scope === 'named_branches' && (
                                                <div className="flex flex-wrap gap-4 py-1 pl-5">
                                                    {branches.map((branch) => (
                                                        <label
                                                            key={branch.id}
                                                            className="flex items-center gap-2"
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                checked={ids.includes(
                                                                    branch.id,
                                                                )}
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    toggle(
                                                                        branch.id,
                                                                        event
                                                                            .target
                                                                            .checked,
                                                                    )
                                                                }
                                                            />
                                                            {branch.name}
                                                        </label>
                                                    ))}
                                                </div>
                                            )}
                                            <label className="flex items-center gap-2">
                                                <input
                                                    type="radio"
                                                    name={field}
                                                    checked={
                                                        scope === 'all_branches'
                                                    }
                                                    onChange={() =>
                                                        choose(field, {
                                                            ...choice,
                                                            scope: 'all_branches',
                                                            branches: [],
                                                        })
                                                    }
                                                />
                                                All branches. Includes current
                                                and future branches.
                                            </label>
                                        </div>
                                    )}
                                </fieldset>
                            );
                        })}
                    </>
                )}
                {selected && !preview && (
                    <label className="block space-y-2">
                        <span className="font-medium">Role name</span>
                        <Input
                            value={name ?? suggestion}
                            placeholder="Suggest a name at review"
                            onChange={(event) => setName(event.target.value)}
                        />
                    </label>
                )}
                {preview && (
                    <>
                        <div>
                            <h3 className="text-base font-medium">
                                {preview.name}
                            </h3>
                            <p className="text-muted-foreground">
                                {templateNames[preview.template]} · Dashboard:{' '}
                                {preview.area.dashboard ? 'Yes' : 'No'} ·
                                Service: {preview.area.service ? 'Yes' : 'No'}
                            </p>
                        </div>
                        <PermissionList role={preview} />
                        <p>
                            You can’t edit this role after creation. It won’t be
                            assigned to anyone or added to any delegation list.
                        </p>
                        {preview.matches.length > 0 && (
                            <section className="space-y-3 rounded-lg border p-4">
                                <h3 className="font-medium">
                                    Existing roles with the same name or
                                    permissions
                                </h3>
                                {preview.matches.map((match) => (
                                    <div key={match.id} className="space-y-2">
                                        <p>
                                            {match.name} #{match.id} ·{' '}
                                            {templateNames[match.template]}
                                        </p>
                                        <PermissionList role={match} />
                                        <Button
                                            variant="outline"
                                            onClick={() => {
                                                reset();
                                                setResult({
                                                    role: match,
                                                    created: false,
                                                });
                                            }}
                                        >
                                            Use existing role #{match.id}
                                        </Button>
                                    </div>
                                ))}
                            </section>
                        )}
                    </>
                )}
                {error && (
                    <p role="alert" className="text-destructive">
                        {error}
                    </p>
                )}
                <div className="flex flex-wrap gap-2">
                    {preview ? (
                        <>
                            <Button onClick={() => submit(preview.ticket)}>
                                {pending
                                    ? 'Creating…'
                                    : preview.matches.length
                                      ? 'Create separate role'
                                      : 'Create role'}
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setSuggestion(preview.name);
                                    setPreview(undefined);
                                }}
                            >
                                Edit choices
                            </Button>
                        </>
                    ) : (
                        <Button
                            disabled={
                                !selected ||
                                (fields.length > 0 &&
                                    !Object.keys(choices).length) ||
                                Object.values(choices).some(
                                    ({ scope, branches }) =>
                                        !scope ||
                                        (scope === 'named_branches' &&
                                            !branches.length),
                                )
                            }
                            onClick={() => submit()}
                        >
                            {pending ? 'Reviewing…' : 'Review role'}
                        </Button>
                    )}
                    <Button variant="ghost" onClick={reset}>
                        Cancel
                    </Button>
                </div>
            </fieldset>
        </section>
    );
}
