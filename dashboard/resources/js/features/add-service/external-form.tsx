import { Check, Plus, Search, X } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Logo } from '@/components/logo';
import PasswordInput from '@/components/password-input';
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
import { Field } from './fields';
import type { SubmitService } from './types';

type Preset = App.Data.External.ExternalPresetOptionData;
type KeyRow = { key: string; secret: boolean };

/**
 * An external service (D159, D162): something that runs elsewhere, which
 * apps reach through the values it holds per environment. The catalog
 * comes from launchroom's preset files, grouped by category and
 * searchable by name, category or variable name. Pick one, name it and,
 * optionally, fill this environment's values right away. A provider with
 * a read-only check is checked when the values are saved.
 */
export function ExternalForm({
    presets,
    consumers,
    submit,
    processing,
    errors,
}: {
    presets: Preset[];
    consumers: { id: string; name: string; logo: string }[];
    submit: SubmitService;
    processing: boolean;
    errors: Record<string, string>;
}) {
    const [preset, setPreset] = useState<Preset | null>(null);
    const [query, setQuery] = useState('');

    if (preset === null) {
        const needle = query.trim().toLowerCase();
        const found = presets.filter(
            (item) =>
                needle === '' ||
                [item.label, item.groupLabel, ...item.keywords].some((word) =>
                    word.toLowerCase().includes(needle),
                ),
        );
        const groups = [...new Set(found.map((item) => item.group))];

        return (
            <div className="flex flex-col gap-5">
                <div className="relative">
                    <Search
                        aria-hidden="true"
                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    />
                    <Input
                        type="search"
                        aria-label="Search providers"
                        placeholder="Search Stripe, OpenAI, SENTRY_DSN…"
                        className="pl-9"
                        value={query}
                        autoFocus
                        onChange={(event) => setQuery(event.target.value)}
                    />
                </div>
                {groups.length === 0 && (
                    <p className="type-small text-muted-foreground">
                        Nothing called “{query.trim()}”. Keys and values holds
                        any set of variables.
                    </p>
                )}
                {groups.map((group) => {
                    const items = found.filter((item) => item.group === group);

                    return (
                        <section key={group} className="grid gap-2">
                            <h3 className="type-label text-muted-foreground">
                                {items[0].groupLabel}
                            </h3>
                            <ul className="grid gap-2 sm:grid-cols-2">
                                {items.map((item) => (
                                    <li key={item.preset} className="flex">
                                        <button
                                            type="button"
                                            onClick={() => setPreset(item)}
                                            className="flex w-full items-center gap-3 rounded-xl border bg-card p-3 text-left transition-colors duration-fast hover:border-border-strong hover:bg-hover/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                                        >
                                            <Logo
                                                kind={item.logo}
                                                name={item.label}
                                                size={32}
                                                decorative
                                            />
                                            <span className="type-label">
                                                {item.label}
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    );
                })}
            </div>
        );
    }

    return (
        <PresetForm
            key={preset.preset}
            preset={preset}
            consumers={consumers}
            onBack={() => setPreset(null)}
            submit={submit}
            processing={processing}
            errors={errors}
        />
    );
}

function PresetForm({
    preset,
    consumers,
    onBack,
    submit,
    processing,
    errors,
}: {
    preset: Preset;
    consumers: { id: string; name: string; logo: string }[];
    onBack: () => void;
    submit: SubmitService;
    processing: boolean;
    errors: Record<string, string>;
}) {
    const [name, setName] = useState(preset.defaultName);
    const [values, setValues] = useState<Record<string, string>>({});
    const [keys, setKeys] = useState<KeyRow[]>([{ key: '', secret: true }]);
    const [connectTo, setConnectTo] = useState<string[]>([]);
    const isValues = preset.preset === 'values';
    const fields = isValues
        ? keys
              .filter((row) => row.key !== '')
              .map((row) => ({
                  key: row.key,
                  label: row.key,
                  secret: row.secret,
                  required: false,
                  placeholder: null,
                  hint: null,
                  choices: [],
              }))
        : preset.fields;
    const keysValid =
        !isValues ||
        (keys.some((row) => row.key !== '') &&
            keys.every((row) => /^[A-Za-z_][A-Za-z0-9_]*$/.test(row.key)));

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();
        submit({
            kind: 'external',
            name,
            preset: preset.preset,
            keys: isValues ? keys.filter((row) => row.key !== '') : undefined,
            values,
            connectTo: connectTo.length > 0 ? connectTo : undefined,
        });
    };

    return (
        <form onSubmit={onSubmit} className="flex flex-col gap-6">
            <div className="flex items-center gap-3 rounded-xl border bg-card p-3">
                <Logo
                    kind={preset.logo}
                    name={preset.label}
                    size={32}
                    decorative
                />
                <span className="flex min-w-0 flex-1 flex-col">
                    <span className="type-label">{preset.label}</span>
                    <span className="type-small text-muted-foreground">
                        {preset.checkable
                            ? 'launchroom checks the values read only when you save. Nothing is sent.'
                            : 'Runs elsewhere. launchroom stores the values; your apps connect.'}
                    </span>
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={onBack}
                >
                    Change
                </Button>
            </div>
            <Field
                id="add-external-name"
                label="Service name"
                error={errors.name}
            >
                <Input
                    id="add-external-name"
                    required
                    autoFocus
                    maxLength={63}
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                />
            </Field>
            {isValues && (
                <fieldset className="grid gap-2">
                    <legend className="mb-1 type-label">Keys</legend>
                    {keys.map((row, index) => (
                        <div key={index} className="flex items-center gap-2">
                            <Input
                                aria-label={`Key ${index + 1}`}
                                className="type-mono"
                                placeholder="API_KEY"
                                value={row.key}
                                onChange={(event) =>
                                    setKeys(
                                        keys.map((item, i) =>
                                            i === index
                                                ? {
                                                      ...item,
                                                      key: event.target.value
                                                          .toUpperCase()
                                                          .replace(
                                                              /[^A-Z0-9_]/g,
                                                              '_',
                                                          ),
                                                  }
                                                : item,
                                        ),
                                    )
                                }
                            />
                            <button
                                type="button"
                                role="checkbox"
                                aria-checked={row.secret}
                                onClick={() =>
                                    setKeys(
                                        keys.map((item, i) =>
                                            i === index
                                                ? {
                                                      ...item,
                                                      secret: !item.secret,
                                                  }
                                                : item,
                                        ),
                                    )
                                }
                                className={cn(
                                    'inline-flex h-9 shrink-0 items-center gap-1.5 rounded-md border px-2.5 type-label',
                                    row.secret
                                        ? 'border-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {row.secret && (
                                    <Check
                                        aria-hidden="true"
                                        className="size-3.5"
                                    />
                                )}
                                Secret
                            </button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                aria-label={`Remove key ${index + 1}`}
                                disabled={keys.length === 1}
                                onClick={() =>
                                    setKeys(keys.filter((_, i) => i !== index))
                                }
                            >
                                <X />
                            </Button>
                        </div>
                    ))}
                    {keys.length < 16 && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="justify-self-start"
                            onClick={() =>
                                setKeys([...keys, { key: '', secret: true }])
                            }
                        >
                            <Plus /> Add a key
                        </Button>
                    )}
                    {errors.keys && (
                        <p className="type-small text-status-error">
                            {errors.keys}
                        </p>
                    )}
                </fieldset>
            )}
            {fields.length > 0 && (
                <fieldset className="grid gap-4">
                    <legend className="mb-1 flex flex-col gap-0.5">
                        <span className="type-label">
                            Values in this environment
                        </span>
                        <span className="type-small text-muted-foreground">
                            Optional now. Other environments get their own
                            values in the service’s settings.
                        </span>
                    </legend>
                    {fields.map((field) => {
                        const id = `add-external-${field.key}`;

                        return (
                            <Field
                                key={field.key}
                                id={id}
                                label={field.label}
                                helper={field.hint ?? undefined}
                                error={
                                    errors[field.key] ??
                                    errors[`values.${field.key}`]
                                }
                            >
                                {field.choices.length > 0 ? (
                                    <Select
                                        value={values[field.key] ?? ''}
                                        onValueChange={(value) =>
                                            setValues({
                                                ...values,
                                                [field.key]: value,
                                            })
                                        }
                                    >
                                        <SelectTrigger id={id}>
                                            <SelectValue placeholder="Pick one" />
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
                                        placeholder={field.placeholder ?? ''}
                                        value={values[field.key] ?? ''}
                                        onChange={(event) =>
                                            setValues({
                                                ...values,
                                                [field.key]: event.target.value,
                                            })
                                        }
                                    />
                                ) : (
                                    <Input
                                        id={id}
                                        placeholder={field.placeholder ?? ''}
                                        value={values[field.key] ?? ''}
                                        onChange={(event) =>
                                            setValues({
                                                ...values,
                                                [field.key]: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </Field>
                        );
                    })}
                </fieldset>
            )}
            {consumers.length > 0 && (
                <fieldset className="grid gap-2">
                    <legend className="mb-1 type-label">Connect it to…</legend>
                    <div className="flex flex-wrap gap-2">
                        {consumers.map((consumer) => {
                            const checked = connectTo.includes(consumer.id);

                            return (
                                <button
                                    key={consumer.id}
                                    type="button"
                                    role="checkbox"
                                    aria-checked={checked}
                                    onClick={() =>
                                        setConnectTo((current) =>
                                            checked
                                                ? current.filter(
                                                      (id) =>
                                                          id !== consumer.id,
                                                  )
                                                : [...current, consumer.id],
                                        )
                                    }
                                    className={cn(
                                        'inline-flex h-9 items-center gap-2 rounded-full border bg-card pr-3 pl-1.5 type-label transition-[border-color,box-shadow] duration-fast focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
                                        checked
                                            ? 'border-foreground shadow-[0_0_0_0.5px_var(--foreground)]'
                                            : 'text-muted-foreground hover:border-border-strong',
                                    )}
                                >
                                    <Logo
                                        kind={consumer.logo}
                                        name={consumer.name}
                                        size={20}
                                        decorative
                                    />
                                    {consumer.name}
                                    {checked && (
                                        <Check
                                            aria-hidden="true"
                                            className="size-3.5"
                                        />
                                    )}
                                </button>
                            );
                        })}
                    </div>
                    {(errors.connectTo ?? errors['connectTo.0']) && (
                        <p className="type-small text-status-error">
                            {errors.connectTo ?? errors['connectTo.0']}
                        </p>
                    )}
                </fieldset>
            )}
            {errors.values && (
                <p className="type-small text-status-error">{errors.values}</p>
            )}
            <div className="flex justify-end">
                <Button
                    type="submit"
                    disabled={processing || name === '' || !keysValid}
                >
                    Add {preset.label}
                </Button>
            </div>
        </form>
    );
}
