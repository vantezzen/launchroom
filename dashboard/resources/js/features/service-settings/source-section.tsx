import { Link, useForm } from '@inertiajs/react';
import { ArrowUpRight, FolderTree, GitBranch, Package } from 'lucide-react';
import { useEffect, useEffectEvent, useId, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { providerLabel, providerLogo } from '@/features/git/providers';
import { cn } from '@/lib/utils';
import services from '@/routes/projects/services';
import { canvas } from '@/routes/projects';
import {
    applyAfterSave,
    DialogSave,
    SaveRow,
    SettingsPage,
    submitterApplies,
} from './section';
import { BucketsSource } from './buckets-source';
import { ExternalSource } from './external-source';
import type { SettingsContext } from './settings-context';
import { ServiceGlyph } from '@/components/service-glyph';
import { SettingsCard, SettingsRow } from '@/components/settings/settings-card';
import { CopyButton } from '@/components/copy-button';
import { UpdatesCard } from '@/features/app-updates/updates-card';
import { PasswordCard } from '@/features/database-password/password-card';
import { UpgradeCard } from '@/features/database-upgrades/upgrade-card';

/** Engines with guided major version upgrades (D148). */
const upgradableEngines: string[] = ['postgres', 'mysql', 'mariadb'];

/** The thing the service runs, as an object: logo, name in mono, chips. */
function SourceHero({
    media,
    eyebrow,
    title,
    chips,
    copy,
    action,
}: {
    media: ReactNode;
    /** Where it comes from, above the name ("GitLab"). */
    eyebrow?: string;
    title: string;
    chips: { icon?: ReactNode; label: string; mono?: boolean }[];
    copy?: string;
    action?: ReactNode;
}) {
    return (
        <div className="flex flex-wrap items-center gap-4 rounded-xl border bg-card p-5 shadow-card">
            {media}
            <div className="flex min-w-0 flex-1 basis-56 flex-col gap-2">
                {eyebrow && (
                    <span className="-mb-1.5 type-small text-muted-foreground">
                        {eyebrow}
                    </span>
                )}
                <div className="flex min-w-0 items-center gap-1">
                    <span className="truncate type-mono text-[15px] font-medium">
                        {title}
                    </span>
                    {copy && <CopyButton value={copy} label={copy} />}
                </div>
                <div className="flex min-w-0 flex-wrap gap-1.5">
                    {chips.map((chip) => (
                        <span
                            key={chip.label}
                            className={cn(
                                'inline-flex h-6 max-w-full min-w-0 items-center gap-1.5 rounded-md border px-2 type-small text-muted-foreground [&_svg]:size-3.5 [&_svg]:shrink-0',
                                chip.mono && 'type-mono-small',
                            )}
                            title={chip.label}
                        >
                            {chip.icon}
                            <span className="truncate">{chip.label}</span>
                        </span>
                    ))}
                </div>
            </div>
            {action}
        </div>
    );
}

/**
 * Another image for an image service: project-wide like the name, staged
 * until each environment deploys (docs/04 §1). Tags resolve to a digest
 * when the deploy starts.
 */
function ChangeImageDialog({
    context,
    open,
    onOpenChange,
}: {
    context: SettingsContext;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const current = context.settings.source.image ?? '';
    const form = useForm({ image: current });
    const image = form.data.image.trim();

    const reseed = useEffectEvent(() => {
        form.setDefaults({ image: current });
        form.reset();
        form.clearErrors();
    });

    useEffect(() => {
        if (open) {
            reseed();
        }
    }, [open]);

    const save = (apply: boolean) => {
        form.transform((data) => ({ image: data.image.trim() }));
        form.patch(services.image(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                onOpenChange(false);
                applyAfterSave(context.route, apply);
            },
        });
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        save(submitterApplies(event));
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="gap-6 sm:max-w-lg">
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col gap-1.5">
                        <DialogTitle>Change image</DialogTitle>
                        <DialogDescription>
                            Every environment of this project runs the new image
                            once it applies. Until then, the current one keeps
                            running.
                        </DialogDescription>
                    </div>
                    <div className="flex flex-col gap-2">
                        <label htmlFor="service-image" className="type-label">
                            Image
                        </label>
                        <Input
                            id="service-image"
                            autoFocus
                            value={form.data.image}
                            onChange={(event) =>
                                form.setData('image', event.target.value)
                            }
                            placeholder="ghcr.io/org/app:1.2"
                            autoComplete="off"
                            spellCheck={false}
                            className="h-11 font-mono text-[15px]"
                        />
                        <InputError message={form.errors.image} />
                        <p className="type-small text-muted-foreground">
                            A tag or a <code>@sha256:</code> digest from Docker
                            Hub or GitHub Container Registry. Tags are pinned to
                            a digest when the deploy starts.
                        </p>
                    </div>
                    <DialogSave
                        route={context.route}
                        name={context.node.name}
                        stages="restart"
                        disabled={image === '' || image === current}
                        busy={form.processing}
                        onCancel={() => onOpenChange(false)}
                        onSave={save}
                    />
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Source: what the service runs. A repository (branch per environment,
 * root directory), an image (resolved to a digest on every deploy) or a
 * database engine.
 */
export function SourceSection({ context }: { context: SettingsContext }) {
    const { settings, canUpdate, node } = context;
    const source = settings.source;
    const [changingImage, setChangingImage] = useState(false);
    const [changingRepository, setChangingRepository] = useState(false);
    const form = useForm<{ branchOverride: string | null }>({
        branchOverride: source.branchOverride,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            branchOverride:
                data.branchOverride === null ||
                data.branchOverride.trim() === ''
                    ? null
                    : data.branchOverride.trim(),
        }));
        form.patch(services.settings(context.route).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => form.setDefaults(),
        });
    };

    if (source.type === 'image') {
        const [name, tag] = (source.image ?? '').split(/:(?=[^/:]+$)/);

        return (
            <SettingsPage
                title="Source"
                description="Runs a published image. Tags resolve to a digest on every deploy."
            >
                <SourceHero
                    media={<ServiceGlyph logo={node.logo} size="lg" />}
                    title={source.image ?? ''}
                    copy={source.image ?? undefined}
                    chips={[
                        { icon: <Package />, label: name || 'image' },
                        ...(tag ? [{ label: tag, mono: true }] : []),
                    ]}
                    action={
                        canUpdate && (
                            <Button
                                variant="outline"
                                data-setting="image"
                                onClick={() => setChangingImage(true)}
                            >
                                Change image
                            </Button>
                        )
                    }
                />
                {context.update && <UpdatesCard service={context.update} />}
                <SettingsCard>
                    <SettingsRow
                        label="Pulled through your registry mirror"
                        description="Your servers fetch each layer once and share it."
                    />
                    <SettingsRow
                        label="Pinned per deploy"
                        description="Each deploy runs the digest it resolved, so a restart doesn’t pick up a newer image."
                    />
                    <SettingsRow
                        label="Build from a repository instead"
                        description="An image service always runs a published image. To build from your code, add the repository as a new service, then move the domains and variables over."
                    />
                </SettingsCard>
                {canUpdate && (
                    <ChangeImageDialog
                        context={context}
                        open={changingImage}
                        onOpenChange={setChangingImage}
                    />
                )}
            </SettingsPage>
        );
    }

    if (source.type === 'bucket') {
        return <BucketsSource context={context} />;
    }

    if (source.type === 'external') {
        return <ExternalSource context={context} />;
    }

    if (source.type === 'database') {
        return (
            <SettingsPage
                title="Source"
                description="A managed database engine. launchroom keeps its data on a volume."
            >
                <SourceHero
                    media={<ServiceGlyph logo={node.logo} size="lg" />}
                    title={node.subtitle}
                    chips={[{ label: `Version ${source.version ?? 'latest'}` }]}
                />
                {upgradableEngines.includes(source.engine ?? '') && (
                    <UpgradeCard
                        serviceInstanceId={node.instanceId}
                        environment={context.route[1]}
                        service={node.id}
                    />
                )}
                {!upgradableEngines.includes(source.engine ?? '') &&
                    source.versions.length > 0 && (
                        <SettingsCard setting="versions" title="Versions">
                            <div className="flex flex-wrap gap-2 px-5 py-4">
                                {source.versions.map((version) => {
                                    const current = version === source.version;

                                    return (
                                        <span
                                            key={version}
                                            className={cn(
                                                'inline-flex h-8 items-center gap-1.5 rounded-lg border px-3 type-mono',
                                                current
                                                    ? 'border-foreground bg-card font-medium'
                                                    : 'text-muted-foreground',
                                            )}
                                        >
                                            {version}
                                            {current && (
                                                <span className="font-sans type-small text-muted-foreground">
                                                    running
                                                </span>
                                            )}
                                        </span>
                                    );
                                })}
                            </div>
                        </SettingsCard>
                    )}
                <PasswordCard
                    serviceInstanceId={node.instanceId}
                    environment={context.route[1]}
                    service={node.id}
                />
            </SettingsPage>
        );
    }

    const provider = providerLabel(source.provider ?? 'github');
    const overridden = form.data.branchOverride !== null;
    const branch = overridden
        ? form.data.branchOverride || source.environmentBranch
        : source.environmentBranch;
    const repositoryHref =
        context.origin?.kind === 'repository' ? context.origin.href : null;

    return (
        <SettingsPage
            title="Source"
            description={
                source.parentName
                    ? `Runs the image built for ${source.parentName}, from the same repository and commit, with its own command.`
                    : branch
                      ? `Pushes to ${branch} deploy this service in this environment.`
                      : 'Pick a branch to deploy this service from.'
            }
        >
            <SourceHero
                media={
                    <Logo
                        kind={providerLogo(source.provider ?? 'github')}
                        size={44}
                        name={provider}
                        decorative
                    />
                }
                eyebrow={provider}
                title={source.repository ?? 'Repository'}
                chips={[
                    ...(source.branch
                        ? [
                              {
                                  icon: <GitBranch />,
                                  label: source.branch,
                                  mono: true,
                              },
                          ]
                        : []),
                    ...(source.rootDirectory && source.rootDirectory !== '/'
                        ? [
                              {
                                  icon: <FolderTree />,
                                  label: source.rootDirectory,
                                  mono: true,
                              },
                          ]
                        : []),
                ]}
                action={
                    <div className="flex flex-wrap gap-2">
                        {repositoryHref && (
                            <Button variant="outline" asChild>
                                <a
                                    href={repositoryHref}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Open on {provider}
                                    <ArrowUpRight aria-hidden="true" />
                                </a>
                            </Button>
                        )}
                        {canUpdate && !source.parentName && (
                            <Button
                                variant="outline"
                                data-setting="repository"
                                onClick={() => setChangingRepository(true)}
                            >
                                Change repository
                            </Button>
                        )}
                    </div>
                }
            />
            {!source.parentName && (
                <form onSubmit={submit}>
                    <SettingsCard>
                        <BranchRow
                            environmentBranch={source.environmentBranch}
                            value={form.data.branchOverride}
                            canUpdate={canUpdate}
                            error={form.errors.branchOverride}
                            onChange={(value) =>
                                form.setData('branchOverride', value)
                            }
                        />
                        <SettingsRow
                            setting="root-directory"
                            label="Root directory"
                            description={
                                !source.rootDirectory ||
                                source.rootDirectory === '/'
                                    ? 'launchroom builds the whole repository. A repository with several apps gets one service per folder.'
                                    : 'The folder launchroom builds, for a repository with several apps. Each folder is its own service.'
                            }
                        >
                            <code className="type-mono text-muted-foreground">
                                {source.rootDirectory || '/'}
                            </code>
                        </SettingsRow>
                    </SettingsCard>
                    {canUpdate && (
                        <SaveRow
                            dirty={form.isDirty}
                            processing={form.processing}
                            onReset={() => form.reset()}
                            stages="rebuild"
                            fields={form.data}
                            labels={{ branchOverride: ['Branch', 'branch'] }}
                        />
                    )}
                </form>
            )}
            {canUpdate && !source.parentName && (
                <ChangeRepositoryDialog
                    context={context}
                    open={changingRepository}
                    onOpenChange={setChangingRepository}
                />
            )}
        </SettingsPage>
    );
}

/**
 * The branch this service deploys from (U35): "Branch main" with Edit.
 * Inheritance shows only in the editor: the environment's branch by
 * default, another one for this service alone.
 */
function BranchRow({
    environmentBranch,
    value,
    canUpdate,
    error,
    onChange,
}: {
    environmentBranch: string | null;
    /** null: follows the environment's branch. */
    value: string | null;
    canUpdate: boolean;
    error?: string;
    onChange: (value: string | null) => void;
}) {
    const [editing, setEditing] = useState(false);
    const id = useId();
    const overridden = value !== null;
    const open = editing || overridden;
    const shown = overridden ? value || environmentBranch : environmentBranch;

    return (
        <div data-setting="branch" className="flex flex-col gap-3 px-5 py-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <span className="type-body font-medium">Branch</span>
                    <span className="type-small text-muted-foreground">
                        {overridden
                            ? `Only this service deploys from it. The environment deploys ${environmentBranch ?? 'no branch'}.`
                            : environmentBranch
                              ? 'The branch of this environment.'
                              : 'This environment deploys no branch yet.'}
                    </span>
                </div>
                <div className="flex min-w-0 items-center gap-2">
                    {shown && !open && (
                        <code className="inline-flex h-7 min-w-0 items-center gap-1.5 truncate rounded-md border px-2 type-mono-small">
                            <GitBranch
                                aria-hidden="true"
                                className="size-3.5 shrink-0 text-muted-foreground"
                            />
                            {shown}
                        </code>
                    )}
                    {canUpdate && !open && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setEditing(true)}
                        >
                            Edit
                        </Button>
                    )}
                </div>
            </div>
            {open && (
                <div className="flex flex-col gap-2 motion-safe:animate-in motion-safe:duration-base motion-safe:fade-in-0">
                    <label htmlFor={id} className="sr-only">
                        Branch for this service
                    </label>
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <Input
                            id={id}
                            autoFocus={editing && !overridden}
                            value={value ?? ''}
                            placeholder={environmentBranch ?? 'main'}
                            disabled={!canUpdate}
                            onChange={(event) => onChange(event.target.value)}
                            className="font-mono text-[13px] sm:w-64"
                            aria-invalid={error ? true : undefined}
                            autoComplete="off"
                            spellCheck={false}
                        />
                        {canUpdate && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => {
                                    onChange(null);
                                    setEditing(false);
                                }}
                            >
                                {environmentBranch
                                    ? `Use the environment's branch (${environmentBranch})`
                                    : 'Cancel'}
                            </Button>
                        )}
                    </div>
                    <InputError message={error} />
                </div>
            )}
        </div>
    );
}

/**
 * Another repository for a service: not an edit (its builds, plan and
 * webhook belong to the repository), so the dialog says how: add the new
 * repository as a service, then move the domains and variables over.
 */
function ChangeRepositoryDialog({
    context,
    open,
    onOpenChange,
}: {
    context: SettingsContext;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [project, environment] = context.route;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="gap-6 sm:max-w-lg">
                <div className="flex flex-col gap-1.5">
                    <DialogTitle>Change repository</DialogTitle>
                    <DialogDescription>
                        A service stays with the repository it was added from,
                        so its builds and history stay together. To deploy
                        another repository, add it as a new service.
                    </DialogDescription>
                </div>
                <ol className="flex flex-col gap-3 rounded-xl bg-recessed p-4">
                    {[
                        'Add the other repository as a service.',
                        `Move the domains and variables from ${context.node.name} to it.`,
                        `Remove ${context.node.name} in its Danger zone.`,
                    ].map((step, index) => (
                        <li key={step} className="flex gap-3 type-body">
                            <span
                                aria-hidden="true"
                                className="flex size-5 shrink-0 items-center justify-center rounded-full border type-small text-muted-foreground tabular-nums"
                            >
                                {index + 1}
                            </span>
                            {step}
                        </li>
                    ))}
                </ol>
                <div className="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button asChild>
                        <Link
                            href={canvas(
                                { project, environment },
                                { query: { add: '1' } },
                            )}
                        >
                            Add a service
                        </Link>
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
