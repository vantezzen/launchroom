import { Link, router } from '@inertiajs/react';
import { ChevronRight, GitPullRequest, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { CopyValue } from '@/components/copy-value';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatArgv, parseArgv } from '@/lib/argv';
import { OptionCards } from '@/components/patterns/option-cards';
import { Section } from '@/components/patterns/section';
import { UnsavedBar } from '@/components/patterns/unsaved-bar';
import {
    ExceptionsEditor,
    exceptionErrors,
} from '@/features/domains/protection-controls';
import { Switch } from '@/components/ui/switch';
import { idleShort } from '@/features/hibernation/hibernation';
import { edit as gitSettings } from '@/routes/git';
import { bypass, settings, strategy } from '@/routes/projects/previews';
import {
    advancedSummary,
    fromHibernateValue,
    hibernateValue,
    NEVER,
    providerName,
} from './preview-settings';
import { formatBytes } from '@/lib/format';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';

type Settings = App.Data.Previews.PreviewSettingsData;

const AUTO = 'auto';

function Field({
    id,
    label,
    help,
    error,
    children,
}: {
    id: string;
    label: string;
    help?: string;
    error?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {help && <p className="type-small text-muted-foreground">{help}</p>}
            <InputError message={error} />
        </div>
    );
}

function ServiceStrategy({
    project,
    service,
    canManage,
    allowProductionClone,
}: {
    project: string;
    service: App.Data.Previews.PreviewServiceData;
    canManage: boolean;
    allowProductionClone: boolean;
}) {
    const [value, setValue] = useState(service.strategy);
    const [source, setSource] = useState(service.cloneSourceId ?? '');
    const [sanitize, setSanitize] = useState(
        formatArgv(service.sanitizeCommand),
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const selected = service.candidates.find(
        (candidate) => candidate.id === source,
    );
    const dirty =
        value !== service.strategy ||
        source !== (service.cloneSourceId ?? '') ||
        sanitize !== formatArgv(service.sanitizeCommand);

    const save = () => {
        const argv = sanitize.trim() === '' ? null : parseArgv(sanitize);

        if (argv === null && sanitize.trim() !== '') {
            setErrors({ sanitizeCommand: 'Close the open quote.' });

            return;
        }

        setProcessing(true);
        router.put(
            strategy([project, service.serviceId]).url,
            {
                strategy: value,
                cloneSourceId: value === 'clone' ? source || null : null,
                sanitizeCommand: value === 'clone' ? argv : null,
            },
            {
                preserveScroll: true,
                onError: (failed) => setErrors(failed),
                onSuccess: () => setErrors({}),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <SettingsCard
            title={service.name}
            description={
                service.engine !== service.name ? service.engine : undefined
            }
            footer={
                canManage ? (
                    <div className="flex items-center justify-between gap-3">
                        <span>Changes apply to new previews.</span>
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={!dirty || processing}
                            onClick={save}
                        >
                            Save
                        </Button>
                    </div>
                ) : undefined
            }
        >
            <SettingsBody className="flex flex-col gap-4">
                <OptionCards
                    label={`${service.name} in previews`}
                    value={value}
                    onChange={(next) => !canManage || setValue(next)}
                    className="sm:grid-cols-3"
                    options={[
                        {
                            value: 'new_empty',
                            title: 'New and empty',
                            description:
                                'New credentials. Migrations and seeds run against it.',
                        },
                        {
                            value: 'clone',
                            title: 'Copy of a database',
                            description: 'Restored from its latest backup.',
                        },
                        {
                            value: 'share',
                            title: 'Share the base',
                            description: 'Reads and writes the base database.',
                        },
                    ]}
                />
                <InputError message={errors.strategy} />

                {value === 'share' && (
                    <p className="flex items-start gap-2 type-small text-status-error">
                        <TriangleAlert
                            aria-hidden="true"
                            className="mt-0.5 size-3.5 shrink-0"
                        />
                        Previews read and write the base environment’s database.
                        Migrations in a pull request run against it. Previews of
                        pull requests from forks get a new empty database
                        instead. Sharing a production database needs “Allow
                        production data in previews”.
                    </p>
                )}

                {value === 'clone' && (
                    <>
                        <Field
                            id={`source-${service.serviceId}`}
                            label="Clone from"
                            help="Restored from the source’s latest backup, so the source takes no load."
                            error={errors.cloneSourceId}
                        >
                            <Select
                                value={source}
                                disabled={!canManage}
                                onValueChange={setSource}
                            >
                                <SelectTrigger
                                    id={`source-${service.serviceId}`}
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Pick a database" />
                                </SelectTrigger>
                                <SelectContent>
                                    {service.candidates.map((candidate) => (
                                        <SelectItem
                                            key={candidate.id}
                                            value={candidate.id}
                                            disabled={!candidate.allowed}
                                        >
                                            {candidate.environment} /{' '}
                                            {candidate.service} (
                                            {candidate.backedUpAt
                                                ? formatBytes(
                                                      candidate.sizeBytes,
                                                      'size unknown',
                                                  )
                                                : 'no backup'}
                                            )
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <ul className="flex flex-col gap-1 type-small text-muted-foreground">
                            {service.candidates
                                .filter((candidate) => !candidate.allowed)
                                .map((candidate) => (
                                    <li key={candidate.id}>
                                        {candidate.environment} /{' '}
                                        {candidate.service}: {candidate.reason}
                                    </li>
                                ))}
                        </ul>
                        {(selected?.production ||
                            (allowProductionClone &&
                                service.candidates.some(
                                    (candidate) => candidate.production,
                                ))) && (
                            <p className="flex items-start gap-2 type-small text-status-progress">
                                <TriangleAlert
                                    aria-hidden="true"
                                    className="mt-0.5 size-3.5 shrink-0"
                                />
                                Production data may contain personal data. Add a
                                sanitize command, and keep previews protected.
                            </p>
                        )}
                        <Field
                            id={`sanitize-${service.serviceId}`}
                            label="Sanitize command (optional)"
                            help="Runs once in the database image after the restore, before the apps start."
                            error={errors.sanitizeCommand}
                        >
                            <Input
                                id={`sanitize-${service.serviceId}`}
                                className="font-mono"
                                value={sanitize}
                                disabled={!canManage}
                                placeholder="psql -c &quot;UPDATE users SET email = id || '@example.com'&quot;"
                                onChange={(event) =>
                                    setSanitize(event.target.value)
                                }
                            />
                        </Field>
                    </>
                )}
            </SettingsBody>
        </SettingsCard>
    );
}

function BypassSecret({
    project,
    settings: current,
}: {
    project: string;
    settings: Settings;
}) {
    const [secret, setSecret] = useState<string | null>(null);

    useEffect(
        () =>
            router.on('flash', (event) => {
                const value = (event as CustomEvent).detail?.flash
                    ?.previewBypassSecret;

                if (typeof value === 'string') {
                    setSecret(value);
                }
            }),
        [],
    );

    return (
        <SettingsCard title="Automated tests">
            <SettingsRow
                label="Bypass secret"
                description={
                    <>
                        CI skips the login with the{' '}
                        <code className="type-mono-small">
                            {current.bypassHeader}
                        </code>{' '}
                        header.
                    </>
                }
            >
                {current.canManage && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            router.post(
                                bypass(project).url,
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        {current.hasBypassSecret
                            ? 'Rotate secret'
                            : 'Generate secret'}
                    </Button>
                )}
            </SettingsRow>
            {secret && (
                <SettingsBody className="flex flex-col gap-1 py-4">
                    <CopyValue value={secret} label="bypass secret" />
                    <p className="type-small text-muted-foreground">
                        Shown once. Store it as a CI secret.
                    </p>
                </SettingsBody>
            )}
        </SettingsCard>
    );
}

/**
 * Previews start from pull requests (U31): shown instead of the settings
 * while no service builds from a connected GitHub, GitLab or Gitea
 * repository (a project from a public URL or images only), with the way
 * to connect one.
 */
export function PullRequestsNeeded({
    enabled,
    canManage,
}: {
    /** Previews are on although nothing sends pull requests. */
    enabled: boolean;
    canManage: boolean;
}) {
    return (
        <section
            aria-labelledby="previews-need-pull-requests"
            className="flex flex-col overflow-hidden rounded-[14px] border bg-card shadow-card sm:flex-row"
        >
            <div
                aria-hidden="true"
                className="flex items-center justify-center gap-3 border-b bg-recessed px-6 py-6 sm:w-44 sm:shrink-0 sm:flex-col sm:border-r sm:border-b-0"
            >
                <GitPullRequest className="size-6 text-muted-foreground" />
                <div className="flex items-center gap-1.5">
                    {(['github', 'gitlab', 'gitea'] as const).map((kind) => (
                        <Logo key={kind} kind={kind} size={20} decorative />
                    ))}
                </div>
            </div>
            <div className="flex min-w-0 flex-1 flex-col gap-3 p-5">
                <div className="flex flex-col gap-1">
                    <h2
                        id="previews-need-pull-requests"
                        className="type-heading"
                    >
                        Previews need a connected repository
                    </h2>
                    <p className="type-body text-muted-foreground">
                        {enabled
                            ? 'Previews are on, but no service here builds from GitHub, GitLab or Gitea, so no pull request reaches launchroom.'
                            : 'Each pull request gets its own copy of this project. Pull requests come from GitHub, GitLab or Gitea, and no service here builds from one of them yet.'}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    {canManage && (
                        <Button asChild size="sm">
                            <Link href={gitSettings()}>Connect GitHub</Link>
                        </Button>
                    )}
                    <LearnMore page="projects/previews">
                        How previews work
                    </LearnMore>
                </div>
            </div>
        </section>
    );
}

/**
 * Project settings → Previews (docs/06 §5, U31): without a connected
 * repository, one card that says so. Otherwise the switch; once on, the
 * three decisions with their defaults (which pull requests, when they
 * hibernate, who can open them) and everything else under Advanced with
 * a one-line summary of what is inside. Settings save through the floating
 * unsaved bar; each database's strategy keeps its own Save.
 */
export function PreviewSettingsSection({
    project,
    settings: current,
}: {
    project: string;
    settings: Settings;
}) {
    const initial = {
        enabled: current.enabled,
        baseEnvironmentId: current.baseEnvironmentId,
        targetBranches: current.targetBranches ?? '',
        requiredLabel: current.requiredLabel ?? '',
        maxConcurrent: current.maxConcurrent,
        expiryDays: current.expiryDays,
        forkPolicy: current.forkPolicy,
        protection: current.protection,
        protectionExceptions: current.protectionExceptions,
        allowProductionClone: current.allowProductionClone,
        hibernation: current.hibernation,
        hibernationIdleMinutes: current.hibernationIdleMinutes,
        hibernationMode: current.hibernationMode,
    };
    const [data, setData] = useState(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const [advancedOpen, setAdvancedOpen] = useState(false);
    const dirty = JSON.stringify(data) !== JSON.stringify(initial);
    const set = <K extends keyof typeof data>(
        key: K,
        value: (typeof data)[K],
    ) => setData((previous) => ({ ...previous, [key]: value }));
    const disabled = !current.canManage;
    const effectiveBase = current.baseOptions.find(
        (option) => option.id === current.effectiveBaseId,
    );
    const provider = providerName(current.pullRequestProvider);
    const advancedErrors = [
        'baseEnvironmentId',
        'maxConcurrent',
        'expiryDays',
        'forkPolicy',
        'allowProductionClone',
    ].some((key) => errors[key] !== undefined);

    const save = () => {
        setProcessing(true);
        router.put(
            settings(project).url,
            {
                ...data,
                targetBranches: data.targetBranches || null,
                requiredLabel: data.requiredLabel || null,
            },
            {
                preserveScroll: true,
                onError: (failed) => setErrors(failed),
                onSuccess: () => setErrors({}),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const unsaved = (
        <UnsavedBar
            open={dirty && current.canManage}
            onReset={() => {
                setData(initial);
                setErrors({});
            }}
            onSave={save}
            saving={processing}
        />
    );

    if (provider === null && !current.enabled) {
        return (
            <PullRequestsNeeded enabled={false} canManage={current.canManage} />
        );
    }

    return (
        // A plain container, not a form: the databases' Save and the
        // bypass secret's buttons live inside Advanced and must not submit.
        <div className="flex flex-col gap-10">
            {provider === null && (
                <PullRequestsNeeded enabled canManage={current.canManage} />
            )}

            <SettingsCard
                footer={
                    <LearnMore page="projects/previews">
                        How previews work
                    </LearnMore>
                }
            >
                <SettingsRow
                    label="Preview environments"
                    description={
                        provider
                            ? `Every pull request on ${provider} gets its own copy with its own address, removed when it closes.`
                            : 'Every pull request gets its own copy with its own address, removed when it closes.'
                    }
                    htmlFor="previews-enabled"
                    inline
                >
                    <Switch
                        id="previews-enabled"
                        checked={data.enabled}
                        disabled={disabled}
                        onCheckedChange={(checked) => set('enabled', checked)}
                    />
                </SettingsRow>
            </SettingsCard>

            {data.enabled && (
                <>
                    <SettingsCard
                        title="Which pull requests"
                        footer={
                            <>
                                Add{' '}
                                <code className="type-mono-small">
                                    [skip preview]
                                </code>{' '}
                                to a title to opt one out.
                            </>
                        }
                    >
                        <SettingsRow
                            label="Into these branches"
                            description="Comma-separated, * matches anything. Empty means every branch."
                            htmlFor="previews-branches"
                        >
                            <div className="flex w-full flex-col gap-1 sm:w-72">
                                <Input
                                    id="previews-branches"
                                    className="font-mono"
                                    value={data.targetBranches}
                                    placeholder="Every branch"
                                    disabled={disabled}
                                    onChange={(event) =>
                                        set(
                                            'targetBranches',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errors.targetBranches} />
                            </div>
                        </SettingsRow>
                        <SettingsRow
                            label="With this label"
                            description="Only pull requests that carry it. Empty means all of them."
                            htmlFor="previews-label"
                        >
                            <div className="flex w-full flex-col gap-1 sm:w-72">
                                <Input
                                    id="previews-label"
                                    className="font-mono"
                                    value={data.requiredLabel}
                                    placeholder="Any label"
                                    disabled={disabled}
                                    onChange={(event) =>
                                        set('requiredLabel', event.target.value)
                                    }
                                />
                                <InputError message={errors.requiredLabel} />
                            </div>
                        </SettingsRow>
                    </SettingsCard>

                    <SettingsCard title="When nobody opens them">
                        <SettingsRow
                            label="Hibernate after"
                            description="A preview stops without a visit, databases included, and starts again on the next one."
                            htmlFor="previews-hibernate"
                        >
                            <Select
                                value={hibernateValue(
                                    data.hibernation,
                                    data.hibernationIdleMinutes,
                                )}
                                disabled={disabled}
                                onValueChange={(value) =>
                                    setData((previous) => ({
                                        ...previous,
                                        ...fromHibernateValue(
                                            value,
                                            previous.hibernationIdleMinutes,
                                        ),
                                    }))
                                }
                            >
                                <SelectTrigger
                                    id="previews-hibernate"
                                    className="w-36"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {current.hibernationIdleOptions.map(
                                        (minutes) => (
                                            <SelectItem
                                                key={minutes}
                                                value={String(minutes)}
                                            >
                                                {idleShort(minutes)}
                                            </SelectItem>
                                        ),
                                    )}
                                    <SelectItem value={NEVER}>Never</SelectItem>
                                </SelectContent>
                            </Select>
                        </SettingsRow>
                    </SettingsCard>

                    <Section level={2} title="Who can open them">
                        <OptionCards
                            label="Who can open previews"
                            value={data.protection ? 'members' : 'anyone'}
                            onChange={(value) =>
                                disabled ||
                                set('protection', value === 'members')
                            }
                            options={[
                                {
                                    value: 'members',
                                    title: 'Your team and share links',
                                    description:
                                        'Team members sign in. Anyone else needs a share link.',
                                },
                                {
                                    value: 'anyone',
                                    title: 'Anyone with the address',
                                    description:
                                        'Whoever has the link can open it, no sign-in.',
                                },
                            ]}
                        />
                        {data.protection && (
                            <ExceptionsEditor
                                idPrefix="previews"
                                value={data.protectionExceptions}
                                disabled={disabled}
                                errors={exceptionErrors(
                                    errors,
                                    'protectionExceptions',
                                )}
                                onChange={(value) =>
                                    set('protectionExceptions', value)
                                }
                            />
                        )}
                    </Section>

                    <Collapsible
                        open={advancedOpen || advancedErrors}
                        onOpenChange={setAdvancedOpen}
                        className="flex flex-col gap-6"
                    >
                        <CollapsibleTrigger className="group flex w-full items-start gap-2 rounded-md py-1 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                            <ChevronRight
                                aria-hidden="true"
                                className="mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform duration-fast group-data-[state=open]:rotate-90"
                            />
                            <span className="flex min-w-0 flex-col gap-0.5">
                                <span className="type-heading">Advanced</span>
                                <span className="type-small text-muted-foreground">
                                    {advancedSummary(data, current)}
                                </span>
                            </span>
                        </CollapsibleTrigger>
                        <CollapsibleContent className="flex flex-col gap-10">
                            <SettingsCard title="Copies and limits">
                                <SettingsRow
                                    label="Copied from"
                                    description={
                                        effectiveBase
                                            ? `Currently ${effectiveBase.name}.`
                                            : 'Deploy it first.'
                                    }
                                    htmlFor="previews-base"
                                >
                                    <div className="flex w-full flex-col gap-1 sm:w-72">
                                        <Select
                                            value={
                                                data.baseEnvironmentId ?? AUTO
                                            }
                                            disabled={disabled}
                                            onValueChange={(value) =>
                                                set(
                                                    'baseEnvironmentId',
                                                    value === AUTO
                                                        ? null
                                                        : value,
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                id="previews-base"
                                                className="w-full"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value={AUTO}>
                                                    Staging, else production
                                                </SelectItem>
                                                {current.baseOptions.map(
                                                    (option) => (
                                                        <SelectItem
                                                            key={option.id}
                                                            value={option.id}
                                                        >
                                                            {option.name}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                        <InputError
                                            message={errors.baseEnvironmentId}
                                        />
                                    </div>
                                </SettingsRow>
                                <SettingsRow
                                    label="Running at once"
                                    description="More pull requests wait in a queue."
                                    htmlFor="previews-max"
                                >
                                    <div className="flex flex-col gap-1">
                                        <Input
                                            id="previews-max"
                                            type="number"
                                            min={current.maxConcurrentRange.min}
                                            max={current.maxConcurrentRange.max}
                                            className="w-24 tabular-nums"
                                            value={data.maxConcurrent}
                                            disabled={disabled}
                                            onChange={(event) =>
                                                set(
                                                    'maxConcurrent',
                                                    Number(event.target.value),
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.maxConcurrent}
                                        />
                                    </div>
                                </SettingsRow>
                                <SettingsRow
                                    label="Remove after inactivity"
                                    description="Days without new commits. With 0, previews stay until the pull request closes."
                                    htmlFor="previews-expiry"
                                >
                                    <div className="flex flex-col gap-1">
                                        <Input
                                            id="previews-expiry"
                                            type="number"
                                            min={current.expiryDaysRange.min}
                                            max={current.expiryDaysRange.max}
                                            className="w-24 tabular-nums"
                                            value={data.expiryDays}
                                            disabled={disabled}
                                            onChange={(event) =>
                                                set(
                                                    'expiryDays',
                                                    Number(event.target.value),
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.expiryDays}
                                        />
                                    </div>
                                </SettingsRow>
                                {data.hibernation && (
                                    <SettingsRow
                                        label="While a preview wakes"
                                        description={
                                            data.hibernationMode ===
                                            'wake_screen'
                                                ? 'Visitors see a short waking-up page, then the preview. API clients and bots wait.'
                                                : 'Every request waits until the preview is up.'
                                        }
                                    >
                                        <Select
                                            value={data.hibernationMode}
                                            disabled={disabled}
                                            onValueChange={(value) =>
                                                set(
                                                    'hibernationMode',
                                                    value as App.Enums.Hibernation.HibernationMode,
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                className="w-48"
                                                aria-label="While a preview wakes"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="wake_screen">
                                                    Show a wake screen
                                                </SelectItem>
                                                <SelectItem value="hold">
                                                    Requests wait
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </SettingsRow>
                                )}
                            </SettingsCard>

                            <Section
                                level={2}
                                title="Pull requests from forks"
                                description="Forks can run any code."
                            >
                                <OptionCards
                                    label="Pull requests from forks"
                                    value={data.forkPolicy}
                                    onChange={(value) =>
                                        disabled || set('forkPolicy', value)
                                    }
                                    options={[
                                        {
                                            value: 'off',
                                            title: 'No previews',
                                            description:
                                                'Only pull requests from this repository get one.',
                                        },
                                        {
                                            value: 'approval',
                                            title: 'After your approval',
                                            description:
                                                'A maintainer approves each commit. Secrets stay empty.',
                                        },
                                    ]}
                                />
                                <InputError message={errors.forkPolicy} />
                            </Section>

                            <SettingsCard title="Production data">
                                <SettingsRow
                                    label="Allow production data"
                                    description={
                                        current.canAllowProductionClone ? (
                                            <>
                                                Previews may copy or share
                                                production databases. Pull
                                                requests from forks never get
                                                production data.
                                                <InputError
                                                    message={
                                                        errors.allowProductionClone
                                                    }
                                                />
                                            </>
                                        ) : (
                                            'Only owners and admins can change this.'
                                        )
                                    }
                                    htmlFor="previews-production-clone"
                                    inline
                                >
                                    <Switch
                                        id="previews-production-clone"
                                        checked={data.allowProductionClone}
                                        disabled={
                                            disabled ||
                                            !current.canAllowProductionClone
                                        }
                                        onCheckedChange={(checked) =>
                                            set('allowProductionClone', checked)
                                        }
                                    />
                                </SettingsRow>
                            </SettingsCard>

                            <Section
                                level={2}
                                title="Databases in previews"
                                description={`Copies need a backup under ${current.cloneLimitMb.toLocaleString()} MB.`}
                            >
                                {current.services.length === 0 ? (
                                    <p className="type-body text-muted-foreground">
                                        The base environment has no databases.
                                    </p>
                                ) : (
                                    <div className="flex flex-col gap-6">
                                        {current.services.map((service) => (
                                            <ServiceStrategy
                                                key={service.serviceId}
                                                project={project}
                                                service={service}
                                                canManage={current.canManage}
                                                allowProductionClone={
                                                    current.allowProductionClone
                                                }
                                            />
                                        ))}
                                    </div>
                                )}
                            </Section>

                            <BypassSecret
                                project={project}
                                settings={current}
                            />
                        </CollapsibleContent>
                    </Collapsible>
                </>
            )}

            {unsaved}
        </div>
    );
}
