import { router } from '@inertiajs/react';
import { Webhook } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { CopyValue } from '@/components/copy-value';
import InputError from '@/components/input-error';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { EmptyState } from '@/components/patterns/empty-state';
import { MetaLine } from '@/components/patterns/meta-line';
import {
    LearnMore,
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { requestJson } from '@/lib/http';
import { destroy, store } from '@/routes/deploy-hooks';

type Hook = App.Data.Api.DeployHookData;
type Target = App.Data.Api.DeployHookTargetData;

/** "web in shop / production": what a hook deploys, in the reader's words. */
export function hookTarget(hook: {
    serviceName: string;
    projectName: string;
    environmentName: string;
}): string {
    return `${hook.serviceName} in ${hook.projectName} / ${hook.environmentName}`;
}

/** Targets grouped by project, for the picker. */
export function groupTargets(targets: Target[]): [string, Target[]][] {
    const groups = new Map<string, Target[]>();

    for (const target of targets) {
        groups.set(target.projectName, [
            ...(groups.get(target.projectName) ?? []),
            target,
        ]);
    }

    return [...groups.entries()];
}

function HookRow({ hook, canManage }: { hook: Hook; canManage: boolean }) {
    return (
        <SettingsRow
            align="start"
            label={
                <span className="flex flex-wrap items-center gap-2">
                    {hook.name}
                    <span className="type-mono-small font-normal text-muted-foreground">
                        {hook.hint}
                    </span>
                </span>
            }
            description={
                <MetaLine>
                    <span>Deploys {hookTarget(hook)}</span>
                    {hook.lastUsedAt ? (
                        <span>
                            Last called <TimeAgo value={hook.lastUsedAt} />
                        </span>
                    ) : (
                        'Never called'
                    )}
                    {hook.createdBy && `Created by ${hook.createdBy}`}
                </MetaLine>
            }
        >
            {canManage && (
                <ConfirmPopover
                    title={`Revoke ${hook.name}?`}
                    consequence="Its URL stops working right away. Whatever calls it gets an error."
                    confirmLabel="Revoke"
                    tone="destructive"
                    onConfirm={() =>
                        new Promise<void>((resolve) =>
                            router.delete(destroy(hook.id).url, {
                                preserveScroll: true,
                                onFinish: () => resolve(),
                            }),
                        )
                    }
                >
                    <Button variant="destructive" size="sm">
                        Revoke
                    </Button>
                </ConfirmPopover>
            )}
        </SettingsRow>
    );
}

/**
 * Tokens & CLI → For CI → Deploy hooks (D124, docs/16 §1.5): a URL that
 * deploys one service, for a headless CMS or a CI without the CLI. Every
 * member sees them; owners and admins create and revoke. The URL lives only
 * in the dialog's state.
 */
export function DeployHooksCard({
    hooks,
    targets,
    canManage,
    service = false,
    unavailable = null,
}: {
    hooks: Hook[];
    targets: Target[];
    canManage: boolean;
    /** On one service's Settings → Deploy: its own hooks, no app picker. */
    service?: boolean;
    /** Why this service can't get a hook yet (service cards). */
    unavailable?: string | null;
}) {
    const [open, setOpen] = useState(false);
    const empty = !canManage
        ? 'No deploy hooks yet. Owners and admins create them.'
        : service
          ? (unavailable ??
            'No deploy hooks for this app yet. Create one for a CMS or a build service.')
          : targets.length === 0
            ? 'No deploy hooks yet. Deploy an app first, then create one for it.'
            : 'No deploy hooks yet. Create one for a CMS or a build service.';

    return (
        <>
            <SettingsCard
                title="Deploy hooks"
                setting="deploy-hooks"
                description={
                    service
                        ? 'A URL that deploys this app when something calls it, like a CMS after you publish.'
                        : 'A URL that deploys one app when something calls it, like a CMS after you publish.'
                }
                actions={
                    canManage && (
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={targets.length === 0}
                            onClick={() => setOpen(true)}
                        >
                            Create deploy hook
                        </Button>
                    )
                }
                footer={
                    <LearnMore page="projects/deploy-hooks">
                        How deploy hooks work
                    </LearnMore>
                }
            >
                {hooks.length === 0 ? (
                    <SettingsBody>
                        <EmptyState icon={Webhook} variant="plain">
                            {empty}
                        </EmptyState>
                    </SettingsBody>
                ) : (
                    hooks.map((hook) => (
                        <HookRow
                            key={hook.id}
                            hook={hook}
                            canManage={canManage}
                        />
                    ))
                )}
            </SettingsCard>

            {canManage && (
                <CreateHookDialog
                    open={open}
                    onOpenChange={setOpen}
                    targets={targets}
                    service={service}
                />
            )}
        </>
    );
}

function CreateHookDialog({
    open,
    onOpenChange,
    targets,
    service,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    targets: Target[];
    service: boolean;
}) {
    const [name, setName] = useState('');
    const [target, setTarget] = useState(targets[0]?.id ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [created, setCreated] =
        useState<App.Data.Api.CreatedDeployHookData | null>(null);

    const close = (next: boolean) => {
        onOpenChange(next);

        if (!next) {
            if (created) {
                router.reload(service ? {} : { only: ['ci'] });
            }

            setName('');
            setError(null);
            setCreated(null);
        }
    };

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setError(null);

        try {
            setCreated(
                await requestJson<App.Data.Api.CreatedDeployHookData>(
                    'post',
                    store().url,
                    {
                        name: name.trim() === '' ? 'Deploy hook' : name.trim(),
                        target,
                    },
                ),
            );
        } catch (failure) {
            setError(
                failure instanceof Error
                    ? failure.message
                    : 'Could not create the hook.',
            );
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={close}>
            <DialogContent className="sm:max-w-lg">
                {created ? (
                    <div className="flex flex-col gap-5">
                        <div className="flex flex-col gap-1.5">
                            <DialogTitle>Copy the URL</DialogTitle>
                            <DialogDescription>
                                It's shown only once. Paste it where your CMS or
                                build service asks for a deploy hook or webhook.
                                Each call deploys {hookTarget(created.hook)}.
                            </DialogDescription>
                        </div>
                        <CopyValue
                            value={created.url}
                            label="deploy hook URL"
                        />
                        <div className="flex flex-col gap-2">
                            <p className="type-small text-muted-foreground">
                                Try it
                            </p>
                            <CopyValue
                                value={`curl -X POST "${created.url}"`}
                                label="example request"
                            />
                        </div>
                        <DialogFooter>
                            <DialogClose asChild>
                                <Button>Done</Button>
                            </DialogClose>
                        </DialogFooter>
                    </div>
                ) : (
                    <form onSubmit={submit} className="flex flex-col gap-6">
                        <div className="flex flex-col gap-1.5">
                            <DialogTitle>Create deploy hook</DialogTitle>
                            <DialogDescription>
                                Anyone with the URL can start a deploy of this
                                app, nothing else. It can deploy at most 6 times
                                a minute.
                            </DialogDescription>
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="hook-name">Name</Label>
                            <Input
                                id="hook-name"
                                value={name}
                                maxLength={80}
                                placeholder="Contentful"
                                autoFocus
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                            />
                            <p className="type-small text-muted-foreground">
                                Deployments it starts show this name.
                            </p>
                        </div>

                        {service && targets[0] ? (
                            <p className="type-small text-muted-foreground">
                                Each call deploys {hookTarget(targets[0])}.
                            </p>
                        ) : (
                            <div className="grid gap-2">
                                <Label htmlFor="hook-target">
                                    What it deploys
                                </Label>
                                <Select
                                    value={target}
                                    onValueChange={setTarget}
                                >
                                    <SelectTrigger id="hook-target">
                                        <SelectValue placeholder="Pick an app" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {groupTargets(targets).map(
                                            ([project, items]) => (
                                                <SelectGroup key={project}>
                                                    <SelectLabel>
                                                        {project}
                                                    </SelectLabel>
                                                    {items.map((item) => (
                                                        <SelectItem
                                                            key={item.id}
                                                            value={item.id}
                                                        >
                                                            {item.serviceName}
                                                            <span className="text-muted-foreground">
                                                                {
                                                                    item.environmentName
                                                                }
                                                            </span>
                                                        </SelectItem>
                                                    ))}
                                                </SelectGroup>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}

                        <InputError message={error ?? undefined} />

                        <DialogFooter>
                            <DialogClose asChild>
                                <Button type="button" variant="ghost">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button
                                type="submit"
                                disabled={busy || target === ''}
                            >
                                {busy && <Spinner />}
                                Create deploy hook
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}
