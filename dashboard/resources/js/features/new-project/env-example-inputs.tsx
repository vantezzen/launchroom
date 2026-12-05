import { ChevronDown, FileText } from 'lucide-react';
import { useState } from 'react';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { suggestSecret } from './env-example';

export type EnvValue = { value: string; secret: boolean };

/** Rows shown before "Show N more". */
const FIRST = 5;

/** A key's value as typed, or empty with the secret switch by name. */
export function envValue(
    values: Record<string, EnvValue>,
    key: string,
): EnvValue {
    return values[key] ?? { value: '', secret: suggestSecret(key) };
}

/**
 * `.env.example` on the import step (U09a): every key the app reads that
 * nothing else fills, as an optional input with a Secret switch that starts
 * on by name (`*_KEY`, `*_SECRET`, `*_TOKEN`, `PASSWORD`). Filled values
 * become variables of the app in production; empty ones stay unset. The
 * first five show, the rest behind "Show N more".
 */
export function EnvExampleInputs({
    id,
    path,
    keys,
    values,
    onChange,
}: {
    /** Unique per app, for input ids. */
    id: string;
    /** `.env.example` or `apps/web/.env.example`. */
    path: string | null;
    keys: string[];
    values: Record<string, EnvValue>;
    onChange: (values: Record<string, EnvValue>) => void;
}) {
    const [expanded, setExpanded] = useState(false);

    if (keys.length === 0) {
        return null;
    }

    const filled = keys.filter((key) => (values[key]?.value ?? '') !== '');
    // Filled rows stay visible when the list folds again.
    const shown = expanded
        ? keys
        : [
              ...keys.slice(0, FIRST),
              ...keys.slice(FIRST).filter((key) => filled.includes(key)),
          ];
    const hidden = keys.length - shown.length;

    const set = (key: string, next: Partial<EnvValue>) =>
        onChange({ ...values, [key]: { ...envValue(values, key), ...next } });

    return (
        <div className="flex flex-col gap-3 border-t pt-4">
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5">
                <span className="flex items-center gap-2 type-label">
                    <FileText
                        aria-hidden="true"
                        className="size-3.5 shrink-0 text-muted-foreground"
                    />
                    Settings from{' '}
                    <span className="type-mono-small">
                        {path ?? '.env.example'}
                    </span>
                </span>
                <span className="type-small text-muted-foreground">
                    {filled.length > 0
                        ? `${filled.length} of ${keys.length} filled in`
                        : 'All optional'}
                </span>
            </div>

            <ul className="flex flex-col divide-y rounded-[10px] border bg-recessed/60">
                {shown.map((key) => {
                    const current = envValue(values, key);
                    const inputId = `env-${id}-${key}`;

                    return (
                        <li
                            key={key}
                            className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 px-3 py-2.5 sm:grid-cols-[minmax(0,13rem)_minmax(0,1fr)_auto]"
                        >
                            <label
                                htmlFor={inputId}
                                className="min-w-0 truncate type-mono-small text-foreground"
                                title={key}
                            >
                                {key}
                            </label>
                            <Input
                                id={inputId}
                                type={current.secret ? 'password' : 'text'}
                                autoComplete="off"
                                spellCheck={false}
                                placeholder="Not set"
                                value={current.value}
                                onChange={(event) =>
                                    set(key, { value: event.target.value })
                                }
                                className="col-span-2 h-8 bg-card font-mono text-[13px] sm:col-span-1"
                            />
                            <label
                                className={cn(
                                    'row-start-1 flex items-center gap-2 justify-self-end type-small sm:row-auto',
                                    current.secret
                                        ? 'text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                <Switch
                                    checked={current.secret}
                                    onCheckedChange={(secret) =>
                                        set(key, { secret })
                                    }
                                    aria-label={`${key} is a secret`}
                                />
                                Secret
                            </label>
                        </li>
                    );
                })}
            </ul>

            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <p className="type-small text-muted-foreground">
                    Empty ones stay unset. You can change them later under
                    Variables.
                </p>
                {(hidden > 0 || expanded) && keys.length > FIRST && (
                    <button
                        type="button"
                        onClick={() => setExpanded(!expanded)}
                        aria-expanded={expanded}
                        className="inline-flex items-center gap-1 rounded-sm type-label text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        {expanded ? 'Show fewer' : `Show ${hidden} more`}
                        <ChevronDown
                            aria-hidden="true"
                            className={cn(
                                'size-3.5 transition-transform duration-fast',
                                expanded && 'rotate-180',
                            )}
                        />
                    </button>
                )}
            </div>
        </div>
    );
}
