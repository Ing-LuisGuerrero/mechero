import { Label } from '@/components/ui/label';

export default function PreparationField({
    checked,
    disabled,
    onChange,
}: {
    checked: boolean;
    disabled: boolean;
    onChange: (value: boolean) => void;
}) {
    return (
        <div className="grid gap-1">
            <Label className="flex min-h-9 items-center gap-2">
                <input
                    type="checkbox"
                    className="size-4 accent-orange-600"
                    checked={checked}
                    disabled={disabled}
                    onChange={(event) => onChange(event.target.checked)}
                />
                Requires preparation
            </Label>
            <p className="text-sm text-muted-foreground">
                {checked
                    ? 'Unassigned items go to General preparation.'
                    : 'Ready for waiter delivery as soon as the round is sent.'}
            </p>
        </div>
    );
}
