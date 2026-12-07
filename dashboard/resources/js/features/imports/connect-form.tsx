import { ChevronRight, CircleX, Info } from 'lucide-react';
import { Fragment } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import PasswordInput from '@/components/password-input';
import { LearnMore } from '@/components/patterns/learn-more';
import { LiveWait } from '@/components/patterns/live-wait';
import { ScopeRows } from '@/components/patterns/scope-rows';
import type { ScopeRow } from '@/components/patterns/scope-rows';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { SourceLogo } from './source-picker';
import { sourceDocs, tokenNoun, tokenPath } from './sources';
import type { SourceOption } from './sources';

export type ConnectValues = {
    token: string;
    baseUrl: string;
    allowPrivateNetwork: boolean;
    keep: boolean;
    /** The team or workspace to read, for hosted platforms with teams (empty: all). */
    scope: string;
    /** A two-factor code for platforms that only have a dashboard login (CapRover); never stored. */
    code: string;
};

/** Validation errors from `imports.sources.store`: token, baseUrl, kind and one `scopes.<n>` per missing scope. */
export type ConnectErrors = Partial<Record<string, string>>;

/**
 * Missing scopes as rows: "read:sensitive: to read variable values" becomes
 * the scope and its reason (the server's `scopes.<n>` errors), plus any
 * `MissingScope` a stopped discovery reported.
 */
export function missingScopeRows(
    errors: ConnectErrors,
    missing: App.Data.Imports.MissingScope[] = [],
): ScopeRow[] {
    const fromErrors = Object.entries(errors)
        .filter(([key, message]) => key.startsWith('scopes.') && message)
        .map(([key, message]) => {
            const [scope, ...rest] = (message ?? '').split(': ');

            return {
                id: key,
                label: rest.length > 0 ? scope : (message ?? ''),
                reason: rest.length > 0 ? rest.join(': ') : undefined,
                state: 'missing' as const,
            };
        });

    return [
        ...fromErrors,
        ...missing.map((scope) => ({
            id: `missing.${scope.scope}`,
            label: scope.scope,
            reason: scope.reason,
            state: 'missing' as const,
        })),
    ];
}

/**
 * Step 2, Connect (docs/notes 04 §2): the panel's address for self-hosted
 * sources, one masked token field with where to find it as a path under the
 * label, and "What launchroom can do with it" with the read-only sentence.
 * Errors stay where they belong (address, token, a missing scope as its own
 * row) and keep what was typed. While the token is checked the body is a
 * live wait.
 */
export function ConnectForm({
    option,
    values,
    onChange,
    verifying = false,
    errors = {},
    canAllowPrivateNetwork = false,
}: {
    option: SourceOption;
    values: ConnectValues;
    onChange: (values: ConnectValues) => void;
    verifying?: boolean;
    errors?: ConnectErrors;
    /** Owners may let a panel on a private address be reached (R5). */
    canAllowPrivateNetwork?: boolean;
}) {
    const before = option.prerequisite;
    const missing = missingScopeRows(errors);
    // A missing scope marks the row that names it ("… (read:sensitive)")
    // instead of standing beside a row that still shows a check.
    const marked = new Set<string>();
    const scopes: ScopeRow[] = [
        ...option.scopes.map((label) => {
            const gap = missing.find((row) => label.includes(`(${row.label})`));

            if (gap) {
                marked.add(gap.id);

                return { ...gap, id: label, label };
            }

            return { id: label, label };
        }),
        ...missing.filter((row) => !marked.has(row.id)),
    ];
    const set = <K extends keyof ConnectValues>(
        key: K,
        value: ConnectValues[K],
    ) => onChange({ ...values, [key]: value });

    if (verifying) {
        return (
            <LiveWait
                media={<SourceLogo kind={option.kind} size={44} />}
                status={`Checking the ${tokenNoun(option)} with ${option.label}`}
                hint="This usually takes a few seconds."
                timeoutSeconds={30}
                fallback={
                    option.needsBaseUrl
                        ? `Still waiting for ${option.label} to answer. Check that ${values.baseUrl || 'its address'} opens from your server.`
                        : `Still waiting for ${option.label} to answer.`
                }
            />
        );
    }

    return (
        <div className="flex flex-col gap-5">
            {before && <Note tone="info">{before}</Note>}

            {option.needsBaseUrl && (
                <Field
                    id="import-base-url"
                    label={`${option.label} address`}
                    hint={`The address you open ${option.label} on.`}
                    error={errors.baseUrl}
                >
                    <Input
                        id="import-base-url"
                        type="url"
                        inputMode="url"
                        autoComplete="off"
                        spellCheck={false}
                        placeholder={option.baseUrlPlaceholder ?? 'https://'}
                        value={values.baseUrl}
                        onChange={(event) => set('baseUrl', event.target.value)}
                        aria-invalid={errors.baseUrl ? true : undefined}
                        aria-describedby="import-base-url-hint"
                        className="font-mono"
                    />
                </Field>
            )}

            {option.needsBaseUrl && canAllowPrivateNetwork && (
                <CheckRow
                    id="import-private"
                    checked={values.allowPrivateNetwork}
                    onChange={(checked) => set('allowPrivateNetwork', checked)}
                    label="It's on my own network"
                    hint="Allows private addresses (10.x, 192.168.x). This choice is recorded in the audit log."
                />
            )}

            <Field
                id="import-token"
                label={option.tokenLabel}
                hint={<TokenPath path={tokenPath(option)} />}
                aside={
                    <LearnMore
                        page={sourceDocs(option)}
                        className="type-small"
                    />
                }
                error={errors.token ?? errors.kind}
            >
                <PasswordInput
                    id="import-token"
                    autoComplete="off"
                    spellCheck={false}
                    value={values.token}
                    onChange={(event) => set('token', event.target.value)}
                    aria-invalid={errors.token ? true : undefined}
                    aria-describedby="import-token-hint"
                    className="font-mono"
                />
            </Field>

            {(option.tokenNote || option.tokenCommand) && (
                <TokenHelp
                    note={option.tokenNote}
                    command={option.tokenCommand}
                    label={option.label}
                />
            )}

            {option.scopeLabel && (
                <Field
                    id="import-scope"
                    label={`${option.scopeLabel} (optional)`}
                    hint={option.scopeHint}
                    error={errors.scope}
                >
                    <Input
                        id="import-scope"
                        autoComplete="off"
                        spellCheck={false}
                        placeholder={option.scopePlaceholder ?? undefined}
                        value={values.scope}
                        onChange={(event) => set('scope', event.target.value)}
                        aria-invalid={errors.scope ? true : undefined}
                        aria-describedby="import-scope-hint"
                        className="font-mono"
                    />
                </Field>
            )}

            {option.codeLabel && (
                <Field
                    id="import-code"
                    label={`${option.codeLabel} (optional)`}
                    hint={option.codeHint}
                    error={errors.code}
                >
                    <Input
                        id="import-code"
                        autoComplete="one-time-code"
                        inputMode="numeric"
                        spellCheck={false}
                        placeholder="123456"
                        value={values.code}
                        onChange={(event) => set('code', event.target.value)}
                        aria-invalid={errors.code ? true : undefined}
                        aria-describedby="import-code-hint"
                        className="max-w-40 font-mono"
                    />
                </Field>
            )}

            <ScopeRows rows={scopes} footnote={option.readOnly} />

            <CheckRow
                id="import-keep"
                checked={values.keep}
                onChange={(checked) => set('keep', checked)}
                label="Keep this connection after the import"
                hint={
                    option.codeLabel
                        ? `Otherwise launchroom deletes its ${option.label} session when the import ends.`
                        : `Otherwise launchroom deletes the ${tokenNoun(option)} when the import ends.`
                }
            />
        </div>
    );
}

/**
 * The source once connected: logo, account and Change. Shown as the done
 * Connect step while launchroom reads and plans.
 */
export function ConnectedRow({
    kind,
    label,
    account,
    baseUrl,
    action,
}: {
    kind: App.Enums.Imports.ImportSourceKind;
    label: string;
    account: string | null;
    baseUrl?: string | null;
    action?: ReactNode;
}) {
    return (
        <div className="flex min-w-0 items-center gap-3.5 rounded-xl border bg-card px-4 py-3">
            <SourceLogo kind={kind} size={32} />
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="type-label">Connected to {label}</span>
                <span className="truncate type-small text-muted-foreground">
                    {account ?? 'Account read'}
                    {baseUrl && (
                        <span className="font-mono"> at {hostOf(baseUrl)}</span>
                    )}
                </span>
            </span>
            {action}
        </div>
    );
}

/**
 * What to pick when creating the token, and the platform's own command
 * that creates one, with copy.
 */
function TokenHelp({
    note,
    command,
    label,
}: {
    note: string | null;
    command: string | null;
    label: string;
}) {
    return (
        <div className="flex flex-col gap-2 rounded-lg bg-recessed px-3.5 py-3">
            {note && (
                <p className="flex items-start gap-2 type-small">
                    <Info
                        aria-hidden="true"
                        className="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                    />
                    {note}
                </p>
            )}
            {command && (
                <div className="flex flex-col gap-1">
                    <span className="type-small text-muted-foreground">
                        Or create it with the {label} CLI:
                    </span>
                    <span className="flex min-w-0 items-center gap-1 rounded-md border bg-card py-1 pr-1 pl-2.5">
                        <code className="min-w-0 flex-1 type-mono-small [overflow-wrap:anywhere]">
                            {command}
                        </code>
                        <CopyButton value={command} label="command" size="xs" />
                    </span>
                </div>
            )}
        </div>
    );
}

/** "Railway › Account settings › Tokens" under the token label. */
function TokenPath({ path }: { path: string[] }) {
    return (
        <span className="flex flex-wrap items-center gap-x-1 gap-y-0.5">
            <span className="sr-only">Where to find it: </span>
            {path.map((part, index) => (
                <Fragment key={part}>
                    {index > 0 && (
                        <ChevronRight
                            aria-hidden="true"
                            className="size-3 text-faint"
                        />
                    )}
                    <span
                        className={cn(
                            index === path.length - 1 && 'text-foreground',
                        )}
                    >
                        {part}
                    </span>
                </Fragment>
            ))}
        </span>
    );
}

function CheckRow({
    id,
    checked,
    onChange,
    label,
    hint,
}: {
    id: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
    hint: string;
}) {
    return (
        <div className="flex items-start gap-2.5">
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(next) => onChange(next === true)}
                className="mt-0.5"
            />
            <div className="grid gap-0.5">
                <Label htmlFor={id}>{label}</Label>
                <p className="type-small text-muted-foreground">{hint}</p>
            </div>
        </div>
    );
}

function Field({
    id,
    label,
    hint,
    aside,
    error,
    children,
}: {
    id: string;
    label: string;
    hint?: ReactNode;
    aside?: ReactNode;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-col gap-1">
                <div className="flex items-baseline justify-between gap-3">
                    <Label htmlFor={id}>{label}</Label>
                    {aside}
                </div>
                {hint && (
                    <div
                        id={`${id}-hint`}
                        className="type-small text-muted-foreground"
                    >
                        {hint}
                    </div>
                )}
            </div>
            {children}
            {error && (
                <p
                    role="alert"
                    className="flex items-start gap-1.5 type-small text-status-error"
                >
                    <CircleX
                        aria-hidden="true"
                        className="mt-0.5 size-3.5 shrink-0"
                    />
                    {error}
                </p>
            )}
        </div>
    );
}

export function Note({
    tone,
    children,
}: {
    tone: 'info' | 'error';
    children: ReactNode;
}) {
    const Icon = tone === 'error' ? CircleX : Info;

    return (
        <p
            role={tone === 'error' ? 'alert' : undefined}
            className="flex items-start gap-2.5 rounded-lg border bg-card px-3.5 py-2.5 type-body"
        >
            <Icon
                aria-hidden="true"
                className={cn(
                    'mt-0.5 size-4 shrink-0',
                    tone === 'error'
                        ? 'text-status-error'
                        : 'text-muted-foreground',
                )}
            />
            <span>
                {tone === 'error' && <span className="sr-only">Error: </span>}
                {children}
            </span>
        </p>
    );
}

function hostOf(url: string): string {
    try {
        return new URL(url).host;
    } catch {
        return url;
    }
}
