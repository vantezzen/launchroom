import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { providers } from '@/features/backups/destination-form';
import type { Provider } from '@/features/backups/destination-form';
import { cn } from '@/lib/utils';
import storage from '@/routes/projects/services/storage';

type Settings = App.Data.Buckets.BucketStorageSettingsData;

type Values = {
    provider: Provider;
    endpoint: string;
    region: string;
    pathStyle: boolean;
    accessKeyId: string;
    secretAccessKey: string;
    buckets: { name: string; remote: string }[];
    copyFiles: boolean;
    allowPrivateNetwork: boolean;
};

const order: Provider[] = ['r2', 's3', 'b2', 'hetzner', 'other'];

function Field({
    id,
    label,
    helper,
    error,
    children,
}: {
    id: string;
    label: string;
    helper?: ReactNode;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {helper && (
                <p className="type-small text-muted-foreground">{helper}</p>
            )}
            <InputError message={error} />
        </div>
    );
}

function initial(settings: Settings): Values {
    return {
        provider: 'r2',
        endpoint: '',
        region: providers.r2.region,
        pathStyle: true,
        accessKeyId: '',
        secretAccessKey: '',
        buckets: settings.buckets.map((name) => ({ name, remote: name })),
        copyFiles: settings.hasFilesHere,
        allowPrivateNetwork: false,
    };
}

/**
 * Keep a Bucket service's files at a provider in one environment (D150):
 * which provider and where, the bucket there for each bucket of the
 * service (the same names by default), the keys, and whether the files on
 * the server are copied there first. Saving lists each bucket with the
 * keys; nothing is stored when that fails.
 */
export function ExternalStorageSheet({
    open,
    onOpenChange,
    settings,
    route,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    settings: Settings;
    route: [string, string, string];
}) {
    const form = useForm<Values>(initial(settings));
    const preset = providers[form.data.provider];
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (open) {
            form.setData(initial(settings));
            form.clearErrors();
        }
        // Reset only when the sheet opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const choose = (provider: Provider) => {
        form.setData((data) => ({
            ...data,
            provider,
            region: providers[provider].region,
            pathStyle: provider !== 's3',
        }));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(storage.store(route).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            size="lg"
            media={<Logo kind={preset.logo} size={32} decorative />}
            title="Keep the files at a provider"
            description={`For ${settings.environmentName}. Apps get the same variables, pointing at the provider.`}
            footer={
                <div className="flex flex-wrap items-center justify-end gap-2">
                    <Button variant="ghost" onClick={() => onOpenChange(false)}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="external-storage-form"
                        disabled={
                            form.processing ||
                            form.data.endpoint.trim() === '' ||
                            form.data.accessKeyId.trim() === '' ||
                            form.data.secretAccessKey === ''
                        }
                    >
                        {form.processing && <Spinner />}
                        {form.data.copyFiles && settings.hasFilesHere
                            ? 'Check and copy'
                            : 'Check and save'}
                    </Button>
                </div>
            }
        >
            <form
                id="external-storage-form"
                onSubmit={submit}
                className="flex flex-col"
            >
                <SheetSection title="Provider">
                    <div
                        role="radiogroup"
                        aria-label="Provider"
                        className="grid grid-cols-2 gap-2 sm:grid-cols-3"
                    >
                        {order.map((key) => {
                            const selected = form.data.provider === key;

                            return (
                                <button
                                    key={key}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    onClick={() => choose(key)}
                                    className={cn(
                                        'flex items-center gap-2.5 rounded-lg border bg-card px-3 py-2.5 text-left transition-[border-color] duration-fast',
                                        selected
                                            ? 'border-foreground shadow-[0_0_0_0.5px_var(--foreground)]'
                                            : 'hover:border-border-strong',
                                    )}
                                >
                                    <Logo
                                        kind={providers[key].logo}
                                        size={20}
                                        decorative
                                    />
                                    <span className="truncate type-body">
                                        {key === 'other'
                                            ? 'Other'
                                            : providers[key].label}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <p className="type-small text-muted-foreground">
                        {preset.hint}
                    </p>
                </SheetSection>

                <SheetSection title="Where">
                    <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_10rem]">
                        <Field
                            id="storage-endpoint"
                            label="Endpoint"
                            error={errors.endpoint}
                        >
                            <Input
                                id="storage-endpoint"
                                className="font-mono"
                                placeholder={preset.endpoint}
                                autoComplete="off"
                                spellCheck={false}
                                value={form.data.endpoint}
                                onChange={(event) =>
                                    form.setData('endpoint', event.target.value)
                                }
                            />
                        </Field>
                        <Field
                            id="storage-region"
                            label="Region"
                            error={errors.region}
                        >
                            <Input
                                id="storage-region"
                                className="font-mono"
                                placeholder="auto"
                                autoComplete="off"
                                spellCheck={false}
                                value={form.data.region}
                                onChange={(event) =>
                                    form.setData('region', event.target.value)
                                }
                            />
                        </Field>
                    </div>
                    <label className="flex items-center justify-between gap-4">
                        <span className="flex flex-col gap-0.5">
                            <span className="type-body">
                                Path-style addresses
                            </span>
                            <span className="type-small text-muted-foreground">
                                The bucket in the path instead of the host name.
                                Amazon S3 uses host names.
                            </span>
                        </span>
                        <Switch
                            checked={form.data.pathStyle}
                            onCheckedChange={(checked) =>
                                form.setData('pathStyle', checked)
                            }
                            aria-label="Path-style addresses"
                        />
                    </label>
                </SheetSection>

                <SheetSection title="Buckets at the provider">
                    <ul className="flex flex-col gap-2">
                        {form.data.buckets.map((bucket, index) => (
                            <li
                                key={bucket.name}
                                className="grid grid-cols-[minmax(0,10rem)_minmax(0,1fr)] items-center gap-3"
                            >
                                <Label
                                    htmlFor={`storage-bucket-${index}`}
                                    className="truncate type-mono"
                                >
                                    {bucket.name}
                                </Label>
                                <Input
                                    id={`storage-bucket-${index}`}
                                    className="font-mono"
                                    autoComplete="off"
                                    spellCheck={false}
                                    value={bucket.remote}
                                    onChange={(event) =>
                                        form.setData(
                                            'buckets',
                                            form.data.buckets.map((each, i) =>
                                                i === index
                                                    ? {
                                                          ...each,
                                                          remote: event.target
                                                              .value,
                                                      }
                                                    : each,
                                            ),
                                        )
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                    <p className="type-small text-muted-foreground">
                        Create them at the provider first. Apps that name a
                        bucket in their code need the same names there.
                    </p>
                    <InputError message={errors.buckets} />
                </SheetSection>

                <SheetSection title="Keys">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="storage-access-key"
                            label="Access key ID"
                            error={errors.accessKeyId}
                        >
                            <Input
                                id="storage-access-key"
                                className="font-mono"
                                autoComplete="off"
                                spellCheck={false}
                                value={form.data.accessKeyId}
                                onChange={(event) =>
                                    form.setData(
                                        'accessKeyId',
                                        event.target.value,
                                    )
                                }
                            />
                        </Field>
                        <Field
                            id="storage-secret"
                            label="Secret access key"
                            error={errors.secretAccessKey}
                        >
                            <PasswordInput
                                id="storage-secret"
                                className="font-mono"
                                autoComplete="off"
                                value={form.data.secretAccessKey}
                                onChange={(event) =>
                                    form.setData(
                                        'secretAccessKey',
                                        event.target.value,
                                    )
                                }
                            />
                        </Field>
                    </div>
                    <p className="type-small text-muted-foreground">
                        launchroom lists each bucket with these keys before
                        saving, then stores them encrypted. They need read and
                        write access.
                    </p>
                </SheetSection>

                <SheetSection title="Files">
                    {settings.hasFilesHere ? (
                        <label className="flex items-start gap-3">
                            <Checkbox
                                checked={form.data.copyFiles}
                                onCheckedChange={(checked) =>
                                    form.setData('copyFiles', checked === true)
                                }
                                className="mt-0.5"
                            />
                            <span className="flex flex-col gap-0.5">
                                <span className="type-body">
                                    Copy the files on this server there first
                                </span>
                                <span className="type-small text-muted-foreground">
                                    Apps switch once the copy is done. The files
                                    on this server stay until you remove the
                                    volume.
                                </span>
                            </span>
                        </label>
                    ) : (
                        <p className="type-body text-muted-foreground">
                            The bucket never ran here, so there is nothing to
                            copy.
                        </p>
                    )}
                    <InputError message={errors.copy} />
                    <p className="type-small text-muted-foreground">
                        {form.data.provider === 'other'
                            ? 'The provider'
                            : preset.label}{' '}
                        keeps these files. launchroom doesn’t back them up.
                    </p>
                    {settings.canAllowPrivateNetwork && (
                        <label className="flex items-start gap-3">
                            <Checkbox
                                checked={form.data.allowPrivateNetwork}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'allowPrivateNetwork',
                                        checked === true,
                                    )
                                }
                                className="mt-0.5"
                            />
                            <span className="flex flex-col gap-0.5">
                                <span className="type-body">
                                    Storage on a private network
                                </span>
                                <span className="type-small text-muted-foreground">
                                    Allows a LAN or mesh address and plain http.
                                    Instance owners only.
                                </span>
                            </span>
                        </label>
                    )}
                    <InputError message={errors.allowPrivateNetwork} />
                    <InputError message={errors.provider} />
                </SheetSection>
            </form>
        </SidePanel>
    );
}

/**
 * New keys for the provider (D150): listed with before they are stored,
 * then apps get them with the next deploy.
 */
export function StorageKeysSheet({
    open,
    onOpenChange,
    label,
    route,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    label: string;
    route: [string, string, string];
}) {
    const form = useForm({ accessKeyId: '', secretAccessKey: '' });
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (open) {
            form.reset();
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.patch(storage.update(route).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <SidePanel
            open={open}
            onOpenChange={onOpenChange}
            title="Change keys"
            description={`New keys for ${label}. The old ones keep working at the provider until you revoke them.`}
            footer={
                <div className="flex justify-end gap-2">
                    <Button variant="ghost" onClick={() => onOpenChange(false)}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="storage-keys-form"
                        disabled={
                            form.processing ||
                            form.data.accessKeyId.trim() === '' ||
                            form.data.secretAccessKey === ''
                        }
                    >
                        {form.processing && <Spinner />}
                        Check and save
                    </Button>
                </div>
            }
        >
            <form
                id="storage-keys-form"
                onSubmit={submit}
                className="flex flex-col gap-4"
            >
                <Field
                    id="storage-new-access-key"
                    label="Access key ID"
                    error={errors.accessKeyId}
                >
                    <Input
                        id="storage-new-access-key"
                        className="font-mono"
                        autoComplete="off"
                        spellCheck={false}
                        value={form.data.accessKeyId}
                        onChange={(event) =>
                            form.setData('accessKeyId', event.target.value)
                        }
                    />
                </Field>
                <Field
                    id="storage-new-secret"
                    label="Secret access key"
                    error={
                        errors.secretAccessKey ??
                        errors.endpoint ??
                        errors.buckets
                    }
                >
                    <PasswordInput
                        id="storage-new-secret"
                        className="font-mono"
                        autoComplete="off"
                        value={form.data.secretAccessKey}
                        onChange={(event) =>
                            form.setData('secretAccessKey', event.target.value)
                        }
                    />
                </Field>
            </form>
        </SidePanel>
    );
}
