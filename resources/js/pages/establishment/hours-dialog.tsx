import { useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { hours } from '@/routes/establishment';
import ProfileDialog, { useProfileSubmission } from './profile-dialog';

type Period = { start: string; end: string };
type Day = { mode: 'periods' | 'closed' | 'all_day' | null; periods: Period[] };
export type WeeklyHours = Record<string, Day>;

export default function HoursDialog({
    branch,
    weekdays,
    revision,
    close,
}: {
    branch: {
        slug: string;
        hours: WeeklyHours | null;
        timeZone: string | null;
    };
    weekdays: string[];
    revision: string;
    close: () => void;
}) {
    const { restaurant, options } = useProfileSubmission(close);
    const initial: WeeklyHours =
        branch.hours ??
        Object.fromEntries(
            weekdays.map((day) => [day, { mode: null, periods: [] }]),
        );
    const form = useForm({ revision, hours: initial });
    const { processing, data } = form;
    const unset = weekdays.filter((day) => !data.hours[day].mode);
    const first = weekdays.find((day) => data.hours[day].mode);
    const errors: Record<string, string> = form.errors;
    const zone = branch.timeZone
        ? `Local time in ${branch.timeZone.replaceAll('_', ' ')}.`
        : 'Use local time. Confirm the time zone in Branch details.';
    function change(day: string, next: Day) {
        form.setData('hours', { ...data.hours, [day]: next });
        form.clearErrors();
    }
    function copyToUnsetDays(day: string) {
        const next = { ...data.hours };
        for (const key of unset) next[key] = data.hours[day];
        form.setData('hours', next);
    }
    return (
        <ProfileDialog
            title={`Weekly hours · /${branch.slug}`}
            description={`${zone} Leave unfinished days unset. The profile needs at least one open day.`}
            processing={processing}
            dirty={form.isDirty}
            close={close}
            submit={() =>
                form.submit(hours([restaurant, branch.slug]), options)
            }
        >
            <InputError message={errors.hours} />
            <div className="divide-y">
                {weekdays.map((day) => {
                    const { mode, periods } = data.hours[day];
                    const error = Object.entries(errors).find(([key]) =>
                        key.startsWith(`hours.${day}.`),
                    )?.[1];
                    return (
                        <div
                            key={day}
                            className="space-y-2 py-3 first:pt-0 last:pb-0"
                        >
                            <label className="flex flex-wrap items-center justify-between gap-2 text-sm font-medium">
                                {day}
                                <select
                                    className="h-9 w-40 max-w-full rounded-md border border-input bg-background px-2 font-normal shadow-xs"
                                    value={mode ?? ''}
                                    disabled={processing}
                                    onChange={(event) => {
                                        const next = event.target
                                            .value as Day['mode'];
                                        change(day, {
                                            mode: next || null,
                                            periods:
                                                next === 'periods'
                                                    ? [{ start: '', end: '' }]
                                                    : [],
                                        });
                                    }}
                                >
                                    <option value="">Not set</option>
                                    <option value="periods">Set hours</option>
                                    <option value="all_day">
                                        Open 24 hours
                                    </option>
                                    <option value="closed">Closed</option>
                                </select>
                            </label>
                            {periods.map((period, i) => (
                                <div
                                    key={i}
                                    className="flex flex-wrap items-center gap-2 max-[365px]:grid max-[365px]:grid-cols-2"
                                >
                                    {(['start', 'end'] as const).map((key) => (
                                        <label
                                            className="grid min-w-0 flex-1 gap-1 text-xs text-muted-foreground"
                                            key={key}
                                        >
                                            {key === 'start'
                                                ? 'Opens'
                                                : 'Closes'}
                                            <Input
                                                type="time"
                                                className="min-w-0 px-1 text-sm text-foreground sm:px-3"
                                                required
                                                aria-label={`${day} ${key} ${i + 1}`}
                                                value={period[key]}
                                                readOnly={processing}
                                                onChange={(event) =>
                                                    change(day, {
                                                        mode,
                                                        periods: periods.with(
                                                            i,
                                                            {
                                                                ...period,
                                                                [key]: event
                                                                    .target
                                                                    .value,
                                                            },
                                                        ),
                                                    })
                                                }
                                            />
                                        </label>
                                    ))}
                                    {periods.length > 1 && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="mt-5 max-[365px]:col-span-2 max-[365px]:mt-0 max-[365px]:w-auto max-[365px]:justify-self-end"
                                            aria-label={`Remove ${day} period ${i + 1}`}
                                            disabled={processing}
                                            onClick={() =>
                                                change(day, {
                                                    mode,
                                                    periods: periods.filter(
                                                        (_, index) =>
                                                            index !== i,
                                                    ),
                                                })
                                            }
                                        >
                                            <Trash2 />
                                            <span className="hidden max-[365px]:inline">
                                                Remove period
                                            </span>
                                        </Button>
                                    )}
                                </div>
                            ))}
                            <InputError message={error} />
                            {mode === 'periods' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={processing}
                                    aria-label={`Add period for ${day}`}
                                    onClick={() =>
                                        change(day, {
                                            mode,
                                            periods: [
                                                ...periods,
                                                { start: '', end: '' },
                                            ],
                                        })
                                    }
                                >
                                    <Plus /> Add period
                                </Button>
                            )}
                            {day === first &&
                                unset.length > 0 &&
                                periods.every((p) => p.start && p.end) && (
                                    <button
                                        type="button"
                                        className="block py-1 text-sm text-primary underline-offset-4 hover:underline"
                                        disabled={processing}
                                        onClick={() => copyToUnsetDays(day)}
                                    >
                                        Copy {day} to unset days ({unset.length}
                                        )
                                    </button>
                                )}
                        </div>
                    );
                })}
            </div>
        </ProfileDialog>
    );
}
