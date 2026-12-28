import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import PasswordInput from '@/components/password-input';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { update } from '@/routes/email-settings';

type Provider = App.Data.Mail.MailProviderData;
type Settings = App.Data.Mail.MailSettingsData;

type Form = {
    provider: App.Enums.Mail.MailProvider | null;
    values: Record<string, string>;
    fromAddress: string;
    fromName: string;
};

// The preset's own hint is about apps, which may send without TLS.
const PORT_HINT =
    'Port 465 uses TLS from the start, other ports have to offer STARTTLS. Many hosts block 25, 465 and 587. If the connection fails, use 2525 or 2587 when your mail server offers one.';

const LOGIN_KEYS = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USERNAME'];

/**
 * The provider and its fields. A saved secret stays when its field is left
 * empty; the values are checked when they are saved.
 */
export function ProviderForm({
    providers,
    settings,
}: {
    providers: Provider[];
    settings: Settings | null;
}) {
    const form = useForm<Form>({
        provider: settings?.provider ?? null,
        values: { ...settings?.values },
        fromAddress: settings?.fromAddress ?? '',
        fromName: settings?.fromName ?? 'launchroom',
    });
    const provider = providers.find((item) => item.id === form.data.provider);
    const saved = provider !== undefined && provider.id === settings?.provider;
    // The server asks for the password again then (SaveMailSettings).
    const otherLogin =
        saved &&
        provider.id === 'smtp' &&
        Boolean(settings?.values.SMTP_USERNAME) &&
        LOGIN_KEYS.some(
            (key) =>
                (form.data.values[key] ?? '').trim().toLowerCase() !==
                (settings?.values[key] ?? '').toLowerCase(),
        );
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(update().url, {
            preserveScroll: true,
            onSuccess: () => {
                const secrets =
                    provider?.fields.filter((field) => field.secret) ?? [];
                const next = {
                    ...form.data,
                    values: {
                        ...form.data.values,
                        ...Object.fromEntries(
                            secrets.map((field) => [field.key, '']),
                        ),
                    },
                };
                form.setData(next);
                form.setDefaults(next);
            },
        });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            <ChoiceTiles
                label="Provider"
                columns={4}
                value={form.data.provider}
                onChange={(id) => {
                    form.clearErrors();
                    form.setData((data) => ({
                        ...data,
                        provider: id,
                        values:
                            id === settings?.provider
                                ? { ...settings.values }
                                : {},
                    }));
                }}
                options={providers.map((item) => ({
                    value: item.id,
                    label: item.name,
                    description: item.usesApi
                        ? 'Sends over HTTPS'
                        : 'Any mail server',
                    media: <Logo kind={item.logo} size={32} decorative />,
                }))}
            />

            {provider && (
                <div className="flex max-w-xl animate-enter flex-col gap-4">
                    {provider.fields.map((field) => {
                        const id = `email-${field.key}`;
                        const shared = {
                            id,
                            autoComplete: 'off',
                            value: form.data.values[field.key] ?? '',
                            onChange: (event: { target: { value: string } }) =>
                                form.setData('values', {
                                    ...form.data.values,
                                    [field.key]: event.target.value,
                                }),
                        };

                        return (
                            <div key={field.key} className="grid gap-2">
                                <Label htmlFor={id}>
                                    {field.label}
                                    {!field.required && (
                                        <span className="font-normal text-muted-foreground">
                                            {' '}
                                            (optional)
                                        </span>
                                    )}
                                </Label>
                                {field.secret ? (
                                    <PasswordInput
                                        {...shared}
                                        placeholder={
                                            saved && !otherLogin
                                                ? 'Saved. Leave empty to keep it.'
                                                : (field.placeholder ?? '')
                                        }
                                    />
                                ) : (
                                    <Input
                                        {...shared}
                                        spellCheck={false}
                                        placeholder={field.placeholder ?? ''}
                                    />
                                )}
                                {field.secret && otherLogin && (
                                    <p className="type-small text-muted-foreground">
                                        Enter the password again. The saved one
                                        is only used with the host, port and
                                        username it was saved for.
                                    </p>
                                )}
                                {(field.key === 'SMTP_PORT' || field.hint) && (
                                    <p className="type-small text-muted-foreground">
                                        {field.key === 'SMTP_PORT'
                                            ? PORT_HINT
                                            : field.hint}
                                    </p>
                                )}
                                <InputError
                                    message={errors[`values.${field.key}`]}
                                />
                            </div>
                        );
                    })}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="email-from">From address</Label>
                            <Input
                                id="email-from"
                                type="email"
                                autoComplete="off"
                                placeholder="launchroom@example.com"
                                value={form.data.fromAddress}
                                onChange={(event) =>
                                    form.setData(
                                        'fromAddress',
                                        event.target.value,
                                    )
                                }
                            />
                            <InputError message={errors.fromAddress} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="email-from-name">From name</Label>
                            <Input
                                id="email-from-name"
                                autoComplete="off"
                                maxLength={100}
                                value={form.data.fromName}
                                onChange={(event) =>
                                    form.setData('fromName', event.target.value)
                                }
                            />
                            <InputError message={errors.fromName} />
                        </div>
                    </div>
                    <p className="type-small text-muted-foreground">
                        {provider.usesApi
                            ? `The address or its domain has to be verified at ${provider.name}.`
                            : 'The mail server has to accept this address as a sender.'}
                    </p>
                    <InputError message={errors.provider} />
                    <div>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                !form.isDirty ||
                                form.data.fromAddress === ''
                            }
                        >
                            {form.processing && <Spinner />}
                            {form.processing ? 'Checking' : 'Save'}
                        </Button>
                    </div>
                </div>
            )}
        </form>
    );
}
