import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { ComponentProps, ReactNode } from 'react';

type AuthFieldProps = {
    id: string;
    label: string;
    /** Validation message shown under the input (server-provided). */
    error?: string;
    /** Helper line under the input (password rules, invitation note). */
    hint?: ReactNode;
} & Omit<ComponentProps<typeof Input>, 'id' | 'aria-invalid'>;

/** Labelled auth input: label, control, optional hint and field error. */
export function AuthField({ id, label, error, hint, ...inputProps }: AuthFieldProps) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} aria-invalid={error ? true : undefined} {...inputProps} />
            {hint ? <p className="text-xs text-muted-foreground">{hint}</p> : null}
            {error ? <p className="text-sm text-destructive">{error}</p> : null}
        </div>
    );
}
