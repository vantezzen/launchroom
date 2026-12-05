import { router } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import environmentRoutes from '@/routes/projects/environments';
import { pathPrefixProblem } from './routing-rules';

/** At most this many paths skip the sign-in (RoutingLimitsData.exceptions). */
export const EXCEPTIONS_LIMIT = 16;

/**
 * Paths that skip the sign-in of a protected environment or preview
 * (U72, D128): webhooks from Stripe, Slack or GitHub can't sign in, so
 * requests under these paths reach the app directly. Explained here, where
 * the sign-in would otherwise stop them.
 */
export function ExceptionsEditor({
    value,
    onChange,
    errors = {},
    disabled = false,
    limit = EXCEPTIONS_LIMIT,
    idPrefix,
}: {
    value: string[];
    onChange: (value: string[]) => void;
    /** Server errors keyed by index ("0", "1") or "new". */
    errors?: Record<string, string | undefined>;
    disabled?: boolean;
    limit?: number;
    idPrefix: string;
}) {
    const [draft, setDraft] = useState('');
    const [problem, setProblem] = useState<string | null>(null);

    const add = () => {
        const prefix = draft.trim();
        const found =
            pathPrefixProblem(prefix) ??
            (value.some((item) => item.toLowerCase() === prefix.toLowerCase())
                ? 'This path is already on the list.'
                : null);

        if (found) {
            setProblem(found);

            return;
        }

        onChange([...value, prefix]);
        setDraft('');
        setProblem(null);
    };

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-0.5">
                <span className="type-body font-medium">
                    Paths that skip the sign-in
                </span>
                <span className="type-small text-muted-foreground">
                    Webhooks from Stripe, Slack or GitHub can’t sign in.
                    Requests under these paths reach your app without it, so
                    check their signatures in your code.{' '}
                    <LearnMore page="projects/domains-and-tls#protection" />
                </span>
            </div>
            {value.length > 0 && (
                <ul
                    className="flex flex-wrap gap-1.5"
                    aria-label="Paths that skip the sign-in"
                >
                    {value.map((prefix, index) => (
                        <li key={prefix} className="flex flex-col gap-1">
                            <span className="inline-flex h-7 items-center gap-1 rounded-md border bg-card pr-1 pl-2 type-mono-small">
                                {prefix}
                                {!disabled && (
                                    <button
                                        type="button"
                                        aria-label={`Remove ${prefix}`}
                                        onClick={() =>
                                            onChange(
                                                value.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                        className="flex size-5 items-center justify-center rounded-sm text-muted-foreground hover:bg-hover hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <X
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </button>
                                )}
                            </span>
                            <InputError message={errors[String(index)]} />
                        </li>
                    ))}
                </ul>
            )}
            {!disabled && value.length < limit && (
                <div className="flex flex-col gap-1">
                    <div className="flex gap-2">
                        <Input
                            id={`${idPrefix}-exception`}
                            aria-label="Path that skips the sign-in"
                            value={draft}
                            placeholder="/api/webhooks"
                            spellCheck={false}
                            autoComplete="off"
                            className="max-w-72 font-mono"
                            aria-invalid={Boolean(problem ?? errors.new)}
                            onChange={(event) => {
                                setDraft(event.target.value);
                                setProblem(null);
                            }}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    add();
                                }
                            }}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            disabled={draft.trim() === ''}
                            onClick={add}
                        >
                            <Plus /> Add path
                        </Button>
                    </div>
                    <InputError message={problem ?? errors.new} />
                </div>
            )}
        </div>
    );
}

/** `{"exceptions.1": "…"}` → `{"1": "…"}` for ExceptionsEditor. */
export function exceptionErrors(
    errors: Record<string, string | undefined>,
    key: string,
): Record<string, string | undefined> {
    const out: Record<string, string | undefined> = {};

    for (const [name, message] of Object.entries(errors)) {
        if (name.startsWith(`${key}.`)) {
            out[name.slice(key.length + 1)] = message;
        } else if (name === key) {
            out.new = message;
        }
    }

    return out;
}

/**
 * Who can open a non-preview environment (U64, D128): everyone, or only
 * team members who sign in with launchroom, with the paths that skip the
 * sign-in. Each change applies right away; its domains follow without a
 * deploy.
 */
export function EnvironmentProtection({
    project,
    environment,
    protection,
    canEdit,
}: {
    project: string;
    environment: { id: string; name: string };
    protection: App.Data.Domains.EnvironmentProtectionData;
    canEdit: boolean;
}) {
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string | undefined>>(
        {},
    );

    const save = (next: App.Data.Domains.EnvironmentProtectionData) => {
        setBusy(true);
        router.patch(
            environmentRoutes.protection([project, environment.id]).url,
            next,
            {
                preserveScroll: true,
                onError: (failed) => setErrors(failed),
                onSuccess: () => setErrors({}),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div
            data-setting="environment-protection"
            className="flex flex-col gap-4 border-t px-5 py-4"
        >
            <div className="flex items-start justify-between gap-4">
                <span className="flex min-w-0 flex-col gap-0.5">
                    <label
                        htmlFor={`protect-${environment.id}`}
                        className="type-body"
                    >
                        Only team members can open it
                    </label>
                    <span className="type-small text-muted-foreground">
                        {protection.enabled
                            ? `Visitors of ${environment.name} sign in with launchroom first.`
                            : `Anyone with the address can open ${environment.name}.`}
                    </span>
                </span>
                <Switch
                    id={`protect-${environment.id}`}
                    checked={protection.enabled}
                    disabled={!canEdit || busy}
                    onCheckedChange={(enabled) =>
                        save({ ...protection, enabled })
                    }
                />
            </div>
            <InputError message={errors.enabled ?? errors.general} />
            {protection.enabled && (
                <ExceptionsEditor
                    idPrefix={`env-${environment.id}`}
                    value={protection.exceptions}
                    disabled={!canEdit || busy}
                    errors={exceptionErrors(errors, 'exceptions')}
                    onChange={(exceptions) =>
                        save({ ...protection, exceptions })
                    }
                />
            )}
        </div>
    );
}
