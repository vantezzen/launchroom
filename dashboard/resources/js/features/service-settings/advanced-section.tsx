import { useForm } from '@inertiajs/react';
import { Box, ChevronRight, LifeBuoy, Plus, X } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { MetaLine } from '@/components/patterns/meta-line';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import services from '@/routes/projects/services';
import { IconTile, SaveRow, SettingsPage } from './section';
import type { SettingsContext } from './settings-context';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import { CopyButton } from '@/components/copy-button';
import { formatBytes, plural } from '@/lib/format';
import { cn } from '@/lib/utils';

function Value({
    value,
    copy = true,
}: {
    value: string | null;
    copy?: boolean;
}) {
    if (value === null) {
        return (
            <span className="type-small text-muted-foreground">None yet</span>
        );
    }

    return (
        <span className="flex max-w-[min(24rem,60vw)] min-w-0 items-center">
            <code
                className="min-w-0 truncate type-mono-small text-muted-foreground"
                title={value}
            >
                {value}
            </code>
            {copy && <CopyButton value={value} label={value} />}
        </span>
    );
}

const phaseState: Record<string, StatusState> = {
    running: 'active',
    serving: 'active',
    starting: 'progress',
    pending: 'progress',
    draining: 'idle',
    stopped: 'idle',
    failed: 'failed',
};

type ContainerForm = {
    /** One argument per row; [] = the image's own entrypoint. */
    entrypoint: string[];
    capabilities: string[];
};

/**
 * The entrypoint as an argv list: one argument per row, so nothing is
 * ever split or quoted by a shell (docs/09 §1).
 */
function ArgvList({
    value,
    disabled,
    onChange,
}: {
    value: string[];
    disabled: boolean;
    onChange: (value: string[]) => void;
}) {
    return (
        <div className="flex flex-col gap-2">
            {value.length === 0 ? (
                <p className="type-small text-muted-foreground">
                    The image’s own entrypoint is used. Add arguments to replace
                    it. The start command is then passed as its arguments.
                </p>
            ) : (
                <ol className="flex flex-col gap-2">
                    {value.map((argument, index) => (
                        <li key={index} className="flex items-center gap-2">
                            <span className="w-5 shrink-0 text-right type-mono-small text-muted-foreground tabular-nums">
                                {index}
                            </span>
                            <Input
                                value={argument}
                                disabled={disabled}
                                aria-label={`Argument ${index + 1}`}
                                spellCheck={false}
                                autoComplete="off"
                                placeholder={
                                    index === 0
                                        ? '/usr/local/bin/entrypoint'
                                        : 'argument'
                                }
                                className="font-mono text-[13px]"
                                onChange={(event) =>
                                    onChange(
                                        value.map((item, i) =>
                                            i === index
                                                ? event.target.value
                                                : item,
                                        ),
                                    )
                                }
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                disabled={disabled}
                                aria-label={`Remove argument ${index + 1}`}
                                onClick={() =>
                                    onChange(
                                        value.filter((_, i) => i !== index),
                                    )
                                }
                            >
                                <X />
                            </Button>
                        </li>
                    ))}
                </ol>
            )}
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={disabled || value.length >= 256}
                    onClick={() => onChange([...value, ''])}
                >
                    <Plus /> Add argument
                </Button>
            </div>
        </div>
    );
}

/**
 * Entrypoint and capabilities: how the container itself starts. Set by
 * Compose imports (docs/17) and editable here; capabilities only from
 * launchroomd's allow-list (docs/03 §8). A restart, no rebuild.
 */
function ContainerSettings({ context }: { context: SettingsContext }) {
    const { settings, canUpdate } = context;
    const options = settings.advanced.capabilityOptions;
    const form = useForm<ContainerForm>({
        entrypoint: settings.deploy.entrypoint ?? [],
        capabilities: settings.deploy.capabilities,
    });
    const data = form.data;
    const errors = form.errors as Record<string, string | undefined>;
    const entrypointError = Object.entries(errors).find(([key]) =>
        key.startsWith('deploy.entrypoint'),
    )?.[1];
    const capabilitiesError = Object.entries(errors).find(([key]) =>
        key.startsWith('deploy.capabilities'),
    )?.[1];

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((values) => {
            const entrypoint = values.entrypoint.filter(
                (argument) => argument !== '',
            );

            return {
                deploy: {
                    ...settings.deploy,
                    entrypoint: entrypoint.length > 0 ? entrypoint : null,
                    capabilities: options
                        .map((option) => option.name)
                        .filter((name) => values.capabilities.includes(name)),
                },
            };
        });
        form.patch(services.settings(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-8">
            <SettingsCard
                setting="entrypoint"
                title="Entrypoint"
                description="Replaces the image’s ENTRYPOINT, one argument per row. Runs without a shell."
            >
                <SettingsBody>
                    <ArgvList
                        value={data.entrypoint}
                        disabled={!canUpdate}
                        onChange={(entrypoint) =>
                            form.setData('entrypoint', entrypoint)
                        }
                    />
                    <InputError className="mt-2" message={entrypointError} />
                </SettingsBody>
            </SettingsCard>

            <SettingsCard
                setting="capabilities"
                title="Capabilities"
                description={
                    settings.advanced.rootImage
                        ? 'This image starts as root, so launchroom adds all of these when it runs to let it switch to its own user. Every other capability stays dropped.'
                        : 'Containers start with no Linux capabilities. Grant one only when the image needs it to start.'
                }
                footer={
                    capabilitiesError ? (
                        <InputError message={capabilitiesError} />
                    ) : undefined
                }
            >
                {options.map((option) => {
                    const id = `capability-${option.name}`;
                    const checked = data.capabilities.includes(option.name);

                    return (
                        <SettingsRow
                            key={option.name}
                            label={
                                <span className="flex flex-wrap items-baseline gap-x-2">
                                    {option.label}
                                    <code className="type-mono-small font-normal text-muted-foreground">
                                        {option.name}
                                    </code>
                                </span>
                            }
                            description={option.description}
                            htmlFor={id}
                            inline
                        >
                            <Switch
                                id={id}
                                checked={checked}
                                disabled={!canUpdate}
                                onCheckedChange={(on) =>
                                    form.setData(
                                        'capabilities',
                                        on
                                            ? [
                                                  ...data.capabilities,
                                                  option.name,
                                              ]
                                            : data.capabilities.filter(
                                                  (name) =>
                                                      name !== option.name,
                                              ),
                                    )
                                }
                            />
                        </SettingsRow>
                    );
                })}
            </SettingsCard>

            {canUpdate && (
                <SaveRow
                    dirty={form.isDirty}
                    processing={form.processing}
                    onReset={() => form.reset()}
                    stages="restart"
                    fields={form.data}
                    labels={{
                        entrypoint: ['Entrypoint', 'entrypoint'],
                        capabilities: ['Capabilities', 'capabilities'],
                    }}
                />
            )}
        </form>
    );
}

type RuntimeForm = {
    /** '' = Docker's default (64 MB). */
    shmSizeMb: string;
    tmpfs: { target: string; sizeMb: string }[];
    user: string;
};

const MAX_TMPFS = 8;

function megabytes(value: string): number {
    const parsed = Number.parseInt(value, 10);

    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
}

/**
 * Shared memory, in-memory folders and the user (D130). /dev/shm and every
 * folder live in memory, so together they stay within the memory limit;
 * launchroomd checks the same rules again. A restart, no rebuild.
 */
function RuntimeSettings({ context }: { context: SettingsContext }) {
    const { settings, canUpdate } = context;
    const memoryMb = settings.scaling.memoryMb;
    const form = useForm<RuntimeForm>({
        shmSizeMb:
            settings.deploy.shmSizeMb == null
                ? ''
                : String(settings.deploy.shmSizeMb),
        tmpfs: (settings.deploy.tmpfs ?? []).map((folder) => ({
            target: folder.target,
            sizeMb: String(folder.sizeMb),
        })),
        user: settings.deploy.user ?? '',
    });
    const data = form.data;
    const errors = form.errors as Record<string, string | undefined>;
    const errorFor = (prefix: string) =>
        Object.entries(errors).find(([key]) => key.startsWith(prefix))?.[1];
    const inMemory =
        megabytes(data.shmSizeMb) +
        data.tmpfs.reduce((sum, folder) => sum + megabytes(folder.sizeMb), 0);
    const over = inMemory > memoryMb;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((values) => ({
            deploy: {
                ...settings.deploy,
                shmSizeMb:
                    values.shmSizeMb.trim() === ''
                        ? null
                        : megabytes(values.shmSizeMb),
                tmpfs: values.tmpfs
                    .filter((folder) => folder.target.trim() !== '')
                    .map((folder) => ({
                        target: folder.target.trim(),
                        sizeMb: megabytes(folder.sizeMb),
                    })),
                user: values.user.trim() === '' ? null : values.user.trim(),
            },
        }));
        form.patch(services.settings(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-8">
            <SettingsCard
                setting="memory-and-user"
                title="Memory and user"
                description={`Shared memory and in-memory folders use the service’s memory: ${inMemory > 0 ? `${inMemory} MB of ${memoryMb} MB` : `up to ${memoryMb} MB`}.`}
                footer={
                    over ? (
                        <InputError
                            message={`Together they need ${inMemory} MB, more than the memory limit of ${memoryMb} MB. Make them smaller or raise the memory under Scaling.`}
                        />
                    ) : undefined
                }
            >
                <SettingsRow
                    label="Shared memory"
                    description="The size of /dev/shm. Chromium, Puppeteer and some databases need more than Docker’s 64 MB."
                    htmlFor="runtime-shm"
                >
                    <div className="flex flex-col items-end gap-1">
                        <div className="flex items-center gap-2">
                            <Input
                                id="runtime-shm"
                                inputMode="numeric"
                                value={data.shmSizeMb}
                                disabled={!canUpdate}
                                placeholder="64"
                                aria-invalid={
                                    errorFor('deploy.shmSizeMb') !== undefined
                                }
                                className="w-24 text-right tabular-nums"
                                onChange={(event) =>
                                    form.setData(
                                        'shmSizeMb',
                                        event.target.value.replace(/\D/g, ''),
                                    )
                                }
                            />
                            <span className="type-small text-muted-foreground">
                                MB
                            </span>
                        </div>
                        <InputError message={errorFor('deploy.shmSizeMb')} />
                    </div>
                </SettingsRow>
                <SettingsRow
                    label="In-memory folders"
                    description="Fast scratch space, empty again after every restart. Never on a volume."
                >
                    <div className="flex w-full min-w-0 flex-col gap-2 sm:w-auto">
                        {data.tmpfs.map((folder, index) => (
                            <div
                                key={index}
                                className="flex min-w-0 items-center gap-2"
                            >
                                <Input
                                    value={folder.target}
                                    disabled={!canUpdate}
                                    aria-label={`Folder ${index + 1}`}
                                    placeholder="/tmp/cache"
                                    spellCheck={false}
                                    autoComplete="off"
                                    className="min-w-0 flex-1 font-mono text-[13px] sm:w-48"
                                    onChange={(event) =>
                                        form.setData(
                                            'tmpfs',
                                            data.tmpfs.map((item, i) =>
                                                i === index
                                                    ? {
                                                          ...item,
                                                          target: event.target
                                                              .value,
                                                      }
                                                    : item,
                                            ),
                                        )
                                    }
                                />
                                <Input
                                    value={folder.sizeMb}
                                    disabled={!canUpdate}
                                    inputMode="numeric"
                                    aria-label={`Size of folder ${index + 1} in MB`}
                                    placeholder="64"
                                    className="w-20 text-right tabular-nums"
                                    onChange={(event) =>
                                        form.setData(
                                            'tmpfs',
                                            data.tmpfs.map((item, i) =>
                                                i === index
                                                    ? {
                                                          ...item,
                                                          sizeMb: event.target.value.replace(
                                                              /\D/g,
                                                              '',
                                                          ),
                                                      }
                                                    : item,
                                            ),
                                        )
                                    }
                                />
                                <span className="type-small text-muted-foreground">
                                    MB
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    disabled={!canUpdate}
                                    aria-label={`Remove folder ${index + 1}`}
                                    onClick={() =>
                                        form.setData(
                                            'tmpfs',
                                            data.tmpfs.filter(
                                                (_, i) => i !== index,
                                            ),
                                        )
                                    }
                                >
                                    <X />
                                </Button>
                            </div>
                        ))}
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={
                                    !canUpdate || data.tmpfs.length >= MAX_TMPFS
                                }
                                onClick={() =>
                                    form.setData('tmpfs', [
                                        ...data.tmpfs,
                                        { target: '', sizeMb: '64' },
                                    ])
                                }
                            >
                                <Plus /> Add folder
                            </Button>
                        </div>
                        <InputError message={errorFor('deploy.tmpfs')} />
                    </div>
                </SettingsRow>
                <SettingsRow
                    label="Run as user"
                    description="A user name or uid, like node or 1000:1000. Empty runs as the image’s own user. Capabilities stay dropped either way."
                    htmlFor="runtime-user"
                >
                    <div className="flex flex-col items-end gap-1">
                        <Input
                            id="runtime-user"
                            value={data.user}
                            disabled={!canUpdate}
                            placeholder="Image default"
                            spellCheck={false}
                            autoComplete="off"
                            aria-invalid={errorFor('deploy.user') !== undefined}
                            className="w-40 font-mono text-[13px]"
                            onChange={(event) =>
                                form.setData('user', event.target.value)
                            }
                        />
                        <InputError message={errorFor('deploy.user')} />
                    </div>
                </SettingsRow>
            </SettingsCard>

            {canUpdate && (
                <SaveRow
                    dirty={form.isDirty}
                    processing={form.processing}
                    onReset={() => form.reset()}
                    stages="restart"
                    fields={form.data}
                    labels={{
                        shmSizeMb: ['Shared memory', 'memory-and-user'],
                        tmpfs: ['In-memory folders', 'memory-and-user'],
                        user: ['Run as user', 'memory-and-user'],
                    }}
                />
            )}
        </form>
    );
}

function byteSize(text: string): string {
    return formatBytes(new TextEncoder().encode(text).length);
}

/**
 * Config files (D65): written read-only into the container before it
 * starts. Templates and Compose imports set them; shown here to read.
 */
function ConfigFiles({ files }: { files: App.Data.Services.ConfigFile[] }) {
    return (
        <SettingsCard
            setting="config-files"
            title="Config files"
            description="Written into the container before it starts, read-only. They come from the template or Compose file this service was created from."
        >
            {files.map((file) => (
                <SettingsRow
                    key={file.path}
                    label={<code className="type-mono-small">{file.path}</code>}
                    description={byteSize(file.content)}
                >
                    <details className="w-full min-w-0">
                        <summary className="cursor-pointer type-small text-muted-foreground">
                            Show content
                        </summary>
                        <pre className="mt-2 max-h-80 overflow-auto rounded-lg border bg-recessed p-3 type-mono-small whitespace-pre">
                            {file.content}
                        </pre>
                    </details>
                </SettingsRow>
            ))}
        </SettingsCard>
    );
}

/**
 * Advanced (docs/08 §3.7): how the container starts (entrypoint,
 * capabilities), then the raw view for debugging. Docker vocabulary appears
 * only here; ids and containers are read-only and copyable.
 */
export function AdvancedSection({ context }: { context: SettingsContext }) {
    const { advanced, volumes } = context.settings;
    const container = context.node.kind !== 'database';

    return (
        <SettingsPage
            title="Advanced"
            description={
                container
                    ? 'How the container starts. The ids and containers behind this service sit under Details for support.'
                    : 'The ids and containers behind this service, for debugging and support.'
            }
        >
            {container && <ContainerSettings context={context} />}

            {container && <RuntimeSettings context={context} />}

            {container && context.settings.deploy.files.length > 0 && (
                <ConfigFiles files={context.settings.deploy.files} />
            )}

            <SupportDetails
                summary={supportSummary(
                    advanced.workloads.length,
                    volumes.length,
                )}
            >
                <SettingsCard setting="identifiers" title="Identifiers">
                    <SettingsRow label="Service">
                        <Value value={advanced.serviceId} />
                    </SettingsRow>
                    <SettingsRow
                        label="Instance"
                        description="This service in this environment."
                    >
                        <Value value={advanced.instanceId} />
                    </SettingsRow>
                    <SettingsRow label="Environment">
                        <Value value={advanced.environmentId} />
                    </SettingsRow>
                    <SettingsRow label="Active deployment">
                        <Value value={advanced.activeDeploymentId} />
                    </SettingsRow>
                </SettingsCard>

                <SettingsCard setting="runtime" title="Runtime">
                    <SettingsRow label="Docker network">
                        <Value value={advanced.networkName} />
                    </SettingsRow>
                    {advanced.imageRepository !== null && (
                        <SettingsRow label="Image repository">
                            <Value value={advanced.imageRepository} />
                        </SettingsRow>
                    )}
                    <SettingsRow label="Running image">
                        <Value value={advanced.image} />
                    </SettingsRow>
                    {volumes.map((volume) => (
                        <SettingsRow
                            key={volume.id}
                            label="Docker volume"
                            description={volume.mountPath}
                        >
                            <Value value={volume.dockerName} />
                        </SettingsRow>
                    ))}
                </SettingsCard>

                <SettingsCard
                    setting="containers"
                    title="Containers"
                    description={
                        advanced.workloads.length === 0
                            ? 'None running in this environment.'
                            : `${advanced.workloads.length} for the active deployment.`
                    }
                >
                    {advanced.workloads.length === 0 ? (
                        <SettingsRow
                            label="Nothing running"
                            description="Containers appear here after a deploy."
                        />
                    ) : (
                        advanced.workloads.map((workload) => (
                            <SettingsRow
                                key={workload.id}
                                media={
                                    <IconTile>
                                        <Box />
                                    </IconTile>
                                }
                                label={
                                    <code className="type-mono-small">
                                        {workload.id}
                                    </code>
                                }
                                description={
                                    <MetaLine>
                                        {workload.server}
                                        {`container ${workload.containerId?.slice(0, 12) ?? 'not created'}`}
                                        {`${workload.restartCount} ${workload.restartCount === 1 ? 'restart' : 'restarts'}`}
                                    </MetaLine>
                                }
                                inline
                            >
                                <Status
                                    state={phaseState[workload.phase] ?? 'idle'}
                                    label={workload.phase}
                                />
                            </SettingsRow>
                        ))
                    )}
                </SettingsCard>
            </SupportDetails>
        </SettingsPage>
    );
}

/** "4 ids, the running image and 2 containers": what the disclosure holds. */
export function supportSummary(containers: number, volumes: number): string {
    const parts = [
        '4 ids',
        'the running image',
        ...(volumes > 0 ? [plural(volumes, 'volume')] : []),
        ...(containers > 0 ? [plural(containers, 'container')] : []),
    ];

    return `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`;
}

/**
 * The ids, the runtime and the containers behind a service, folded (docs/08
 * §16): support asks for them, the page opens on what a user changes. The
 * cards stay in the DOM, so settings search and `?focus=` still find their
 * `data-setting` anchors: when one of them is revealed, the disclosure
 * opens and brings it into view.
 */
export function SupportDetails({
    summary,
    defaultOpen = false,
    children,
}: {
    summary: string;
    defaultOpen?: boolean;
    children: ReactNode;
}) {
    const [open, setOpen] = useState(defaultOpen);
    const body = useRef<HTMLDivElement>(null);
    const id = useId();

    useEffect(() => {
        const element = body.current;

        if (!element) {
            return;
        }

        const observer = new MutationObserver((records) => {
            const revealed = records
                .map((record) => record.target)
                .find(
                    (target): target is HTMLElement =>
                        target instanceof HTMLElement &&
                        target.hasAttribute('data-setting-flash'),
                );

            if (revealed) {
                setOpen(true);
                window.requestAnimationFrame(() =>
                    revealed.scrollIntoView({ block: 'center' }),
                );
            }
        });
        observer.observe(element, {
            subtree: true,
            attributes: true,
            attributeFilter: ['data-setting-flash'],
        });

        return () => observer.disconnect();
    }, []);

    return (
        <section className="flex flex-col gap-8">
            <button
                type="button"
                aria-expanded={open}
                aria-controls={id}
                onClick={() => setOpen((value) => !value)}
                className="group flex w-full min-w-0 items-center gap-3 rounded-xl border bg-card px-5 py-4 text-left shadow-card transition-colors duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <IconTile>
                    <LifeBuoy />
                </IconTile>
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="type-body font-medium">
                        Details for support
                    </span>
                    <span className="type-small text-muted-foreground">
                        {summary}
                    </span>
                </span>
                <ChevronRight
                    aria-hidden="true"
                    className={cn(
                        'size-4 shrink-0 text-muted-foreground transition-transform duration-fast',
                        open && 'rotate-90',
                    )}
                />
            </button>
            <div
                ref={body}
                id={id}
                hidden={!open}
                className="flex flex-col gap-8"
            >
                {children}
            </div>
        </section>
    );
}
