import { router, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import {
    PermissionList,
    templateNames,
    type Template,
    type Role,
} from '@/components/role-details';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { review, store } from '@/routes/role-creation';

type Review = Omit<Role, 'id'> & {
    ticket: string;
    matches: Role[];
    area: { dashboard: boolean; service: boolean };
};

export default function RoleCreation({
    branches,
    templates,
}: {
    branches: { id: number; name: string }[];
    templates: Template[];
}) {
    const { currentTeam, dashboard } = usePage().props;
    const key = `role-creation:${dashboard!.binding}`;
    const [retry, setRetry] = useState(() =>
        typeof window === 'undefined' ? null : sessionStorage.getItem(key),
    );
    const [open, setOpen] = useState(false);
    const [selected, setSelected] = useState<Template>();
    const [scope, setScope] = useState('');
    const [ids, setIds] = useState<number[]>([]);
    const [name, setName] = useState<string>();
    const [suggestion, setSuggestion] = useState('');
    const [preview, setPreview] = useState<Review>();
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [result, setResult] = useState<{ role: Role; created: boolean }>();
    const scoped = selected?.permissions.some((p) => p.branch_scoped);

    function reset() {
        setOpen(false);
        setSelected(undefined);
        setScope('');
        setIds([]);
        setName(undefined);
        setPreview(undefined);
        setError('');
    }

    function selectBranches(mode: string, branches: number[]) {
        setScope(mode);
        setIds(branches);
        setSuggestion('');
        setError('');
    }

    function toggleBranch(id: number, checked: boolean) {
        selectBranches(
            scope,
            checked ? [...ids, id] : ids.filter((value) => value !== id),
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
                                  scope: scoped ? scope : 'restaurant',
                                  branches: ids,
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
                                Template
                            </legend>
                            {templates.map((t) => (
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
                                            selectBranches('', []);
                                            setName(undefined);
                                        }}
                                    />
                                    {templateNames[t.template]}
                                </label>
                            ))}
                        </fieldset>
                        {selected && <PermissionList role={selected} />}
                        {scoped && (
                            <fieldset className="space-y-2">
                                <legend className="mb-1 font-medium">
                                    Branch access
                                </legend>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="radio"
                                        name="scope"
                                        checked={scope === 'named_branches'}
                                        disabled={!branches.length}
                                        onChange={() =>
                                            selectBranches('named_branches', [])
                                        }
                                    />
                                    Selected branches
                                </label>
                                {!branches.length && (
                                    <p className="text-muted-foreground">
                                        No individual branches are available.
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
                                                    onChange={(event) =>
                                                        toggleBranch(
                                                            branch.id,
                                                            event.target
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
                                        name="scope"
                                        checked={scope === 'all_branches'}
                                        onChange={() =>
                                            selectBranches('all_branches', [])
                                        }
                                    />
                                    All branches. Includes current and future
                                    branches.
                                </label>
                            </fieldset>
                        )}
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
                                (scoped &&
                                    (!scope ||
                                        (scope === 'named_branches' &&
                                            !ids.length)))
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
