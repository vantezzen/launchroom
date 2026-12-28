import { TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { grammar } from '@/types/grammar.generated';
import { looksLikeEnv } from './env-paste';
import { ReferenceInput } from './reference-input';
import { valueWarning } from './value-check';

/** Whether a typed key can't be a variable name. */
export function keyInvalid(key: string): boolean {
    return key !== '' && !grammar.envName.test(key);
}

/** The key of a variable; a whole `.env` pasted into it goes to `onPasteEnv`. */
export function KeyField({
    value,
    onChange,
    helper,
    error,
    autoFocus,
    onPasteEnv,
}: {
    value: string;
    onChange: (key: string) => void;
    helper: ReactNode;
    error?: string;
    autoFocus?: boolean;
    onPasteEnv?: (text: string) => void;
}) {
    const invalid = keyInvalid(value);

    return (
        <div className="flex flex-col gap-2">
            <Label htmlFor="variable-key">Key</Label>
            <Input
                id="variable-key"
                value={value}
                autoFocus={autoFocus}
                autoComplete="off"
                spellCheck={false}
                className="type-mono"
                aria-invalid={invalid || error !== undefined || undefined}
                aria-describedby="variable-key-help"
                onChange={(event) => onChange(event.target.value.trim())}
                onPaste={(event) => {
                    const text = event.clipboardData.getData('text');

                    if (
                        onPasteEnv &&
                        text.includes('\n') &&
                        looksLikeEnv(text)
                    ) {
                        event.preventDefault();
                        onPasteEnv(text);
                    }
                }}
            />
            <p
                id="variable-key-help"
                className={
                    invalid || error
                        ? 'type-small text-status-error'
                        : 'type-small text-muted-foreground'
                }
            >
                {invalid
                    ? 'Use letters, digits and underscores, not starting with a digit.'
                    : (error ?? helper)}
            </p>
        </div>
    );
}

/** The value of a variable, with `${{` references and warnings about odd values. */
export function ValueField({
    value,
    onChange,
    scopes,
    keepsCurrent = false,
}: {
    value: string;
    onChange: (value: string) => void;
    scopes: App.Data.Variables.ReferenceScopeData[];
    /** A saved secret: an empty field keeps its value. */
    keepsCurrent?: boolean;
}) {
    const warning = keepsCurrent && value === '' ? null : valueWarning(value);

    return (
        <div className="flex flex-col gap-2">
            <Label htmlFor="variable-value">Value</Label>
            <ReferenceInput
                id="variable-value"
                value={value}
                onChange={onChange}
                scopes={scopes}
                placeholder={
                    keepsCurrent
                        ? 'Leave empty to keep the current value'
                        : 'Value'
                }
                describedBy="variable-value-help"
            />
            {warning ? (
                <p
                    id="variable-value-help"
                    className="flex items-start gap-1.5 type-small text-foreground"
                >
                    <TriangleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-3.5 shrink-0 text-status-progress"
                    />
                    <span>
                        <span className="sr-only">Warning: </span>
                        {warning}
                    </span>
                </p>
            ) : (
                <p
                    id="variable-value-help"
                    className="type-small text-muted-foreground"
                >
                    Start with <code className="type-mono-small">{'${{'}</code>{' '}
                    to pick a value from another service, or{' '}
                    <code className="type-mono-small">
                        {'${{ secret(32) }}'}
                    </code>{' '}
                    to generate one.
                </p>
            )}
        </div>
    );
}

/** The Secret switch; off and locked for keys the browser build inlines. */
export function SecretField({
    name,
    inlined,
    checked,
    onChange,
}: {
    name: string;
    inlined: boolean;
    checked: boolean;
    onChange: (secret: boolean) => void;
}) {
    return (
        <div className="flex items-start justify-between gap-4 rounded-lg border px-3.5 py-3">
            <div className="flex min-w-0 flex-col gap-0.5">
                <Label htmlFor="variable-secret">Secret</Label>
                <p
                    id="variable-secret-help"
                    className="type-small text-muted-foreground"
                >
                    {inlined
                        ? `${name} is baked into the browser bundle and visible to anyone, so it can’t be a secret.`
                        : 'Hidden after saving and masked in logs. Revealing it is recorded.'}
                </p>
            </div>
            <Switch
                id="variable-secret"
                aria-describedby="variable-secret-help"
                checked={!inlined && checked}
                disabled={inlined}
                onCheckedChange={onChange}
            />
        </div>
    );
}
