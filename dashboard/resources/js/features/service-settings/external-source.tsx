import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { ServiceGlyph } from '@/components/service-glyph';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import external from '@/routes/projects/services/external';
import { SaveRow, SettingsPage } from './section';
import type { SettingsContext } from './settings-context';

type Settings = App.Data.External.ExternalSettingsData;

/** The connection styles as people pick them (connect popover, D159). */
export const externalStyleLabels: Partial<
    Record<App.Enums.ConnectionStyle, string>
> = {
    api: 'Provider names',
    laravel: 'Laravel names',
    smtp: 'SMTP',
    url: 'One URL',
    parts: 'Separate parts',
};

const previewChoices: {
    value: App.Enums.External.ExternalPreviewValues;
    label: string;
    description: string;
}[] = [
    {
        value: 'staging',
        label: 'Use staging’s values',
        description:
            'Previews get a copy of staging’s values, kept up to date.',
    },
    {
        value: 'none',
        label: 'Leave out',
        description:
            'Connections add nothing in previews. Apps there run without it.',
    },
    {
        value: 'production',
        label: 'Use production’s values',
        description:
            'Previews send through your production account. Off while production secrets must differ from previews.',
    },
];

/**
 * Settings → Connection of an external service (D159): where it is, the
 * last check, this environment's values (secrets only as set or not) and
 * which values previews get. Values are variables of the service, so
 * saving stages them like any variable change.
 */
export function ExternalSource({ context }: { context: SettingsContext }) {
    const { node, settings, route } = context;
    const data = settings.external;

    if (!data) {
        return null;
    }

    return (
        <SettingsPage
            title="Connection"
            description="An external service. Connected apps get its values as variables."
        >
            <ExternalHero data={data} logo={node.logo} route={route} />
            <ValuesForm data={data} route={route} />
            <InjectedNames data={data} />
            {!data.isPreview && <PreviewsCard data={data} route={route} />}
        </SettingsPage>
    );
}

function ExternalHero({
    data,
    logo,
    route,
}: {
    data: Settings;
    logo: string;
    route: SettingsContext['route'];
}) {
    const [checking, setChecking] = useState(false);
    const check = data.check;
    const at = data.provider
        ? `At ${data.label}`
        : check?.host
          ? `At ${check.host}`
          : data.label;
    const state: App.Enums.StatusTone = !data.configured
        ? 'warning'
        : check?.state === 'failed'
          ? 'warning'
          : 'active';

    return (
        <div className="flex flex-wrap items-center gap-4 rounded-xl border bg-card p-5 shadow-card">
            <ServiceGlyph logo={logo} size="lg" />
            <div className="flex min-w-0 flex-1 basis-56 flex-col gap-1.5">
                <span className="type-heading break-all">{at}</span>
                <span className="flex min-w-0 items-start gap-1.5 type-small text-muted-foreground">
                    <StatusIcon state={state} />
                    <span className="min-w-0">
                        {!data.configured
                            ? 'No values in this environment yet.'
                            : (check?.message ?? 'Not checked yet.')}
                        {data.configured &&
                            check &&
                            check.state !== 'not_checked' && (
                                <>
                                    {' '}
                                    Checked <TimeAgo value={check.checkedAt} />.
                                </>
                            )}
                    </span>
                </span>
            </div>
            {data.checkable && data.configured && data.canManage && (
                <Button
                    variant="secondary"
                    size="sm"
                    disabled={checking}
                    onClick={() =>
                        router.post(
                            external.check(route).url,
                            {},
                            {
                                preserveScroll: true,
                                preserveState: true,
                                onStart: () => setChecking(true),
                                onFinish: () => setChecking(false),
                            },
                        )
                    }
                >
                    {checking ? 'Checking…' : 'Check again'}
                </Button>
            )}
        </div>
    );
}

function ValuesForm({
    data,
    route,
}: {
    data: Settings;
    route: SettingsContext['route'];
}) {
    const initial = Object.fromEntries(
        data.fields.map(({ field, value }) => [
            field.key,
            field.secret ? '' : (value ?? ''),
        ]),
    );
    const form = useForm<{ values: Record<string, string> }>({
        values: initial,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(external.update(route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                // Secrets are never sent back: the fields empty again.
                form.setDefaults({
                    values: { ...form.data.values, ...secretsCleared(data) },
                });
                form.setData('values', {
                    ...form.data.values,
                    ...secretsCleared(data),
                });
            },
        });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-8">
            <SettingsCard
                setting="external-values"
                title="Values in this environment"
                description="Each environment has its own. Secrets are stored encrypted and never shown again."
            >
                {data.fields.map(({ field, set }) => {
                    const id = `external-${field.key}`;
                    const error =
                        errors[field.key] ?? errors[`values.${field.key}`];

                    return (
                        <SettingsRow
                            key={field.key}
                            setting={id}
                            label={field.label}
                            description={
                                <>
                                    <span className="block type-mono-small">
                                        {field.key}
                                    </span>
                                    {field.hint && (
                                        <span className="block">
                                            {field.hint}
                                        </span>
                                    )}
                                </>
                            }
                            htmlFor={id}
                        >
                            <div className="flex w-full flex-col gap-1 sm:w-80">
                                {field.choices.length > 0 ? (
                                    <Select
                                        disabled={!data.canManage}
                                        value={
                                            form.data.values[field.key] ?? ''
                                        }
                                        onValueChange={(value) =>
                                            form.setData('values', {
                                                ...form.data.values,
                                                [field.key]: value,
                                            })
                                        }
                                    >
                                        <SelectTrigger id={id}>
                                            <SelectValue
                                                placeholder={
                                                    field.secret && set
                                                        ? 'Set'
                                                        : 'Pick one'
                                                }
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {field.choices.map((choice) => (
                                                <SelectItem
                                                    key={choice.value}
                                                    value={choice.value}
                                                >
                                                    {choice.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                ) : field.secret ? (
                                    <PasswordInput
                                        id={id}
                                        autoComplete="off"
                                        disabled={!data.canManage}
                                        placeholder={
                                            set
                                                ? 'Set. Enter a new one to replace it.'
                                                : (field.placeholder ?? '')
                                        }
                                        value={
                                            form.data.values[field.key] ?? ''
                                        }
                                        onChange={(event) =>
                                            form.setData('values', {
                                                ...form.data.values,
                                                [field.key]: event.target.value,
                                            })
                                        }
                                    />
                                ) : (
                                    <Input
                                        id={id}
                                        disabled={!data.canManage}
                                        placeholder={field.placeholder ?? ''}
                                        value={
                                            form.data.values[field.key] ?? ''
                                        }
                                        onChange={(event) =>
                                            form.setData('values', {
                                                ...form.data.values,
                                                [field.key]: event.target.value,
                                            })
                                        }
                                    />
                                )}
                                <InputError message={error} />
                            </div>
                        </SettingsRow>
                    );
                })}
            </SettingsCard>
            {data.canManage && (
                <SaveRow
                    dirty={form.isDirty}
                    processing={form.processing}
                    onReset={() => form.reset()}
                    label={data.checkable ? 'Save and check' : 'Save'}
                    stages="restart"
                    fields={form.data.values}
                />
            )}
        </form>
    );
}

function secretsCleared(data: Settings): Record<string, string> {
    return Object.fromEntries(
        data.fields
            .filter(({ field }) => field.secret)
            .map(({ field }) => [field.key, '']),
    );
}

function InjectedNames({ data }: { data: Settings }) {
    return (
        <SettingsCard
            setting="external-names"
            title="Connection variables"
            description={
                data.connectedTo.length > 0
                    ? `Connected: ${data.connectedTo.join(', ')}. Pick the names when you connect an app on the canvas.`
                    : 'Connect an app to it on the canvas and pick which names it gets.'
            }
        >
            {data.styles.map((style) => (
                <SettingsRow
                    key={style.style}
                    label={externalStyleLabels[style.style] ?? style.style}
                    description={
                        <span className="flex flex-wrap gap-1 pt-1">
                            {style.keys.map((key) => (
                                <span
                                    key={key}
                                    className="rounded-md border bg-recessed px-1.5 py-0.5 type-mono-small text-foreground"
                                >
                                    {key}
                                </span>
                            ))}
                        </span>
                    }
                />
            ))}
        </SettingsCard>
    );
}

function PreviewsCard({
    data,
    route,
}: {
    data: Settings;
    route: SettingsContext['route'];
}) {
    const [saving, setSaving] = useState(false);
    const choose = (value: App.Enums.External.ExternalPreviewValues) => {
        router.patch(
            external.previews(route).url,
            { previews: value },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <SettingsCard
            setting="external-previews"
            title="In previews"
            description={
                data.previewSource
                    ? `Previews use ${data.previewSource}’s values now.`
                    : 'Previews have no values now: connections add nothing there.'
            }
        >
            <div
                role="radiogroup"
                aria-label="Values in previews"
                className="grid gap-2 px-5 py-4"
            >
                {previewChoices.map((choice) => {
                    const locked =
                        choice.value === 'production' && data.productionLocked;
                    const checked = data.previews === choice.value;

                    return (
                        <button
                            key={choice.value}
                            type="button"
                            role="radio"
                            aria-checked={checked}
                            disabled={
                                !data.canManage ||
                                saving ||
                                (locked && !checked)
                            }
                            onClick={() => !checked && choose(choice.value)}
                            className={cn(
                                'flex items-start gap-3 rounded-lg border p-3 text-left transition-colors duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60',
                                checked
                                    ? 'border-foreground bg-card'
                                    : 'hover:border-border-strong',
                            )}
                        >
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full border',
                                    checked && 'border-foreground',
                                )}
                            >
                                {checked && (
                                    <span className="size-2 rounded-full bg-foreground" />
                                )}
                            </span>
                            <span className="flex min-w-0 flex-col gap-0.5">
                                <span className="type-label">
                                    {choice.label}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    {choice.description}
                                </span>
                            </span>
                        </button>
                    );
                })}
            </div>
        </SettingsCard>
    );
}
