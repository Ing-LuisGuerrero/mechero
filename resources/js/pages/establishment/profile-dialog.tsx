import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import SaveButton from '@/components/save-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';

export function ProfileSelect({
    label,
    value,
    options,
    disabled,
    onChange,
    error,
    placeholder = 'Not set',
}: {
    label: string;
    value: string | null;
    options: Record<string, string>;
    disabled: boolean;
    onChange: (value: string | null) => void;
    error?: string;
    placeholder?: string;
}) {
    return (
        <div className="grid min-w-0 gap-2">
            <Label className="grid min-w-0 gap-2">
                {label}
                <select
                    className="h-10 w-full min-w-0 rounded-md border border-input bg-background px-2 text-base font-normal shadow-xs disabled:opacity-70 sm:text-sm"
                    value={value ?? ''}
                    disabled={disabled}
                    onChange={(e) => onChange(e.target.value || null)}
                    aria-invalid={!!error}
                >
                    <option value="">{placeholder}</option>
                    {Object.entries(options).map(([key, name]) => (
                        <option value={key} key={key}>
                            {name}
                        </option>
                    ))}
                </select>
            </Label>
            <InputError message={error} />
        </div>
    );
}

export default function ProfileDialog({
    title,
    description,
    children,
    close,
    submit,
    processing,
    dirty,
}: {
    title: string;
    description: string;
    children: ReactNode;
    close: () => void;
    submit: () => void;
    processing: boolean;
    dirty: boolean;
}) {
    const readOnly = usePage().props.dashboard!.readOnly;
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !processing) close();
            }}
        >
            <DialogContent className="max-h-[92dvh] grid-cols-1 grid-rows-[auto_minmax(0,1fr)] gap-0 overflow-hidden p-0 sm:max-w-xl">
                <DialogHeader className="max-h-[36dvh] overflow-y-auto px-5 pt-5 pb-4 text-left sm:px-6">
                    <DialogTitle className="pr-6 wrap-anywhere">
                        {title}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {description}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="grid min-h-0 grid-cols-1 grid-rows-[minmax(0,1fr)_auto]"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!processing && !readOnly && dirty) submit();
                    }}
                >
                    <fieldset
                        disabled={readOnly}
                        className="min-w-0 space-y-4 overflow-y-auto overscroll-contain px-5 pt-1 pb-5 sm:px-6"
                    >
                        {children}
                    </fieldset>
                    <DialogFooter className="flex-row justify-end border-t px-5 py-3 sm:px-6">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={close}
                        >
                            {readOnly ? 'Done' : 'Cancel'}
                        </Button>
                        {!readOnly && (
                            <SaveButton
                                data-test="profile-save"
                                processing={processing}
                                disabled={!dirty}
                            />
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function useProfileSubmission(close: () => void) {
    const { currentTeam, dashboard } = usePage().props;
    return {
        restaurant: currentTeam!.slug,
        options: {
            headers: { 'X-Dashboard-Context': dashboard!.binding },
            preserveScroll: (page: {
                props: { errors: Record<string, string> };
            }) => !page.props.errors.revision,
            onSuccess: close,
            onError: (errors: Record<string, string>) => {
                if (errors.revision) close();
            },
        },
    };
}
