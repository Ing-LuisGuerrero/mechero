import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import SaveButton from '@/components/save-button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { edit, index, update } from '@/routes/teams';
import type { Team } from '@/types';

export default function TeamEdit({
    team,
    canUpdateTeam,
}: {
    team: Team;
    canUpdateTeam: boolean;
}) {
    return (
        <>
            <Head title={team.name} />

            <div className="space-y-4">
                <h1 className="text-2xl font-semibold tracking-tight wrap-anywhere">
                    {team.name}
                </h1>
                {canUpdateTeam && (
                    <section
                        aria-label="Team details"
                        className="space-y-5 rounded-xl border bg-card p-5 sm:p-6"
                    >
                        <Heading variant="small" title="Team details" />

                        <Form {...update.form(team.slug)} className="space-y-6">
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="name">Team name</Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            className="h-11"
                                            aria-invalid={!!errors.name}
                                            aria-describedby={
                                                errors.name
                                                    ? 'team-name-error'
                                                    : undefined
                                            }
                                            data-test="team-name-input"
                                            defaultValue={team.name}
                                            required
                                        />
                                        <InputError
                                            id="team-name-error"
                                            message={errors.name}
                                        />
                                    </div>

                                    <div className="flex items-center border-t pt-4">
                                        <SaveButton
                                            data-test="team-save-button"
                                            processing={processing}
                                        />
                                    </div>
                                </>
                            )}
                        </Form>
                    </section>
                )}
            </div>
        </>
    );
}

TeamEdit.layout = (props: { team: { name: string; slug: string } }) => ({
    breadcrumbs: [
        {
            title: 'Teams',
            href: index(),
        },
        {
            title: props.team.name,
            href: edit(props.team.slug),
        },
    ],
});
