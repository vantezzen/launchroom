import { Link, router } from '@inertiajs/react';
import { CircleX, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { LearnMore } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fix, secrets as provideSecrets } from '@/routes/deployments';
import { index as registries } from '@/routes/registry-credentials';
import {
    section as serviceSection,
    show as serviceShow,
} from '@/routes/projects/services';
import { shortSha } from '@/lib/format';
import { CopyButton } from '@/components/copy-button';
import { cn } from '@/lib/utils';
import type { QuotedLine } from './failure-excerpt';
import { ChangedSettings, UndoChangeButton } from './undo-change';

type Detail = App.Data.Deployments.DeploymentDetailData;

type Explanation = App.Data.Deployments.FailureExplanationData;

/** A command in the fix text ("Run pnpm install locally…"), for "Copy command". */
function commandIn(text: string): string | null {
    const match = /\bRun (.+?) locally\b/.exec(text);

    return match ? match[1] : null;
}

type FixAction = {
    label: string;
    run: (done?: () => void) => void;
    href?: string;
};

/**
 * The one-click fix of a known failure (flows §6): `set_port`,
 * `raise_health_timeout`, `use_tcp_healthcheck`, `accept_4xx`,
 * `add_capabilities` stage the setting and redeploy (POST …/fix);
 * `fix_volume_owner` redeploys; `free_disk` frees space on the server;
 * `set_root_directory` builds from the folder the plan found an app in;
 * `add_variable` opens the service's variables with the name filled in;
 * `generate_dockerfile` opens Settings → Build with the guided sheet.
 */
export function fixAction(detail: Detail, canFix: boolean): FixAction | null {
    const explanation = detail.failureExplanation;
    const deployment = detail.deployment;
    const args = {
        project: deployment.projectId,
        environment: deployment.environmentId,
        deployment: deployment.id,
    };

    if (!explanation?.action || !canFix) {
        return null;
    }

    const params = explanation.params;

    switch (explanation.action) {
        case 'set_port': {
            const port = Number(params.port);

            return Number.isFinite(port) && port > 0
                ? {
                      label: `Use port ${port} and redeploy`,
                      run: (done) =>
                          router.post(
                              fix(args).url,
                              {
                                  action: 'set_port',
                                  port,
                              },
                              { onFinish: done },
                          ),
                  }
                : null;
        }
        case 'raise_health_timeout': {
            const seconds = Number(params.suggestedSeconds ?? 60);

            return {
                label: `Allow ${seconds}s to start and redeploy`,
                run: (done) =>
                    router.post(
                        fix(args).url,
                        {
                            action: 'raise_health_timeout',
                            seconds,
                        },
                        { onFinish: done },
                    ),
            };
        }
        case 'generate_dockerfile': {
            // docs/20 §3: Settings → Build opens the guided sheet.
            const href = serviceSection(
                {
                    project: deployment.projectId,
                    environment: deployment.environmentId,
                    service: deployment.serviceId,
                    section: 'build',
                },
                {
                    query: {
                        generate: String(params.trigger ?? 'plan_failed'),
                    },
                },
            ).url;

            return {
                label: 'Generate a Dockerfile',
                href,
                run: () => router.visit(href),
            };
        }
        case 'add_variable': {
            const name = String(params.name ?? '');
            // The panel's Variables tab (D121).
            const href = serviceShow(
                {
                    project: deployment.projectId,
                    environment: deployment.environmentId,
                    service: deployment.serviceId,
                    tab: 'variables',
                },
                {
                    query: {
                        add: name,
                        ...(params.buildTime ? { buildTime: '1' } : {}),
                        ...(params.type === 'secret' ? { type: 'secret' } : {}),
                        ...(params.value
                            ? { value: String(params.value) }
                            : {}),
                    },
                },
            ).url;

            return {
                label: `Set up ${name}`,
                href,
                run: () => router.visit(href),
            };
        }
        case 'use_tcp_healthcheck':
        case 'accept_4xx':
        case 'add_capabilities':
        case 'fix_volume_owner': {
            const action = explanation.action;

            return {
                label: redeployLabel(action, params),
                run: (done) =>
                    router.post(fix(args).url, { action }, { onFinish: done }),
            };
        }
        case 'short_gap':
            return {
                label: 'Apply with a short gap',
                run: (done) =>
                    router.post(
                        fix(args).url,
                        { action: 'short_gap' },
                        { onFinish: done },
                    ),
            };
        case 'open_setting': {
            const section = String(params.section ?? 'general');
            const href =
                section === 'registries'
                    ? registries().url
                    : serviceSection(
                          {
                              project: deployment.projectId,
                              environment: deployment.environmentId,
                              service: deployment.serviceId,
                              section,
                          },
                          params.field
                              ? { query: { focus: String(params.field) } }
                              : undefined,
                      ).url;

            return {
                label: `Open ${String(params.label ?? 'settings')}`,
                href,
                run: () => router.visit(href),
            };
        }
        case 'free_disk': {
            const server = String(params.server ?? '');

            return server
                ? {
                      label: `Free space on ${String(params.serverName ?? 'the server')}`,
                      run: (done) =>
                          router.post(
                              fix(args).url,
                              { action: 'free_disk', server },
                              { onFinish: done, preserveScroll: true },
                          ),
                  }
                : null;
        }
        case 'set_root_directory': {
            const directory = String(params.directory ?? '');

            return directory
                ? {
                      label: `Build from ${directory}/ and redeploy`,
                      run: (done) =>
                          router.post(
                              fix(args).url,
                              { action: 'set_root_directory', directory },
                              { onFinish: done },
                          ),
                  }
                : null;
        }
        default:
            return null;
    }
}

/** The button of a fix that stages a setting and redeploys. */
function redeployLabel(
    action: App.Enums.FailureFixAction,
    params: Explanation['params'],
): string {
    switch (action) {
        case 'use_tcp_healthcheck':
            return 'Check over TCP and redeploy';
        case 'accept_4xx':
            return 'Accept 4xx and redeploy';
        case 'add_capabilities':
            return 'Allow it to switch users and redeploy';
        case 'fix_volume_owner':
            return params.uid
                ? `Give new volumes to user ${String(params.uid)} and redeploy`
                : 'Give new volumes to the app’s user and redeploy';
        default:
            return 'Fix and redeploy';
    }
}

/**
 * Explained failure (Laravel error page, direction §9.7): a human title,
 * the reassurance, cause and fix in plain sentences, then actions (the
 * one-click fix when the catalogue has one, jump to the error line, copy
 * the command). Unknown failures fall back to the failure class's hint and
 * the raw first line. Never a red border around the card: the icon and
 * title carry the state.
 */
export function FailureCard({
    detail,
    errorLine,
    excerpt = [],
    fromApp = false,
    onJump,
    canFix,
}: {
    detail: Detail;
    errorLine: number | null;
    /** The error line with a line of context around it, quoted in the card (DPL-2). */
    excerpt?: QuotedLine[];
    /** The excerpt is what the app printed last, not lines around an error. */
    fromApp?: boolean;
    onJump: (line: number) => void;
    canFix: boolean;
}) {
    const failure = detail.failure;
    const explanation: Explanation | null = detail.failureExplanation;
    const action = fixAction(detail, canFix);
    const undo = canFix ? detail.undo : null;

    if (!failure) {
        return null;
    }

    const title = explanation?.title ?? failure.title;
    const command = explanation ? commandIn(explanation.fix) : null;
    // Nothing broke: launchroom stopped to ask (D118). Amber, not red.
    const asks = explanation?.key === 'short_gap';
    const Icon = asks ? TriangleAlert : CircleX;
    const docs = explanation?.docs ?? failure.docs;
    const asksSecrets =
        canFix &&
        explanation?.action === 'provide_secrets' &&
        explanation.secrets.length > 0;
    const serving = detail.serving
        ? `Your site is still serving ${shortSha(detail.serving.commitSha) ?? 'the previous version'}.`
        : null;

    return (
        <section
            role="alert"
            aria-labelledby="failure-title"
            className="flex gap-4 rounded-[14px] border bg-card p-5 shadow-card"
        >
            <span
                className={cn(
                    'flex size-9 shrink-0 items-center justify-center rounded-full max-sm:hidden',
                    asks
                        ? 'bg-status-progress-soft text-status-progress'
                        : 'bg-status-error-soft text-status-error',
                )}
            >
                <Icon aria-hidden="true" className="size-[18px]" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-3">
                <div className="flex items-start justify-between gap-x-4">
                    <h2 id="failure-title" className="type-heading">
                        {explanation
                            ? asks
                                ? title
                                : `${failureVerb(failure.class)}: ${lower(title)}`
                            : title}
                    </h2>
                    {/* The failure class and the raw message, for a bug
                        report or a support thread. */}
                    <CopyButton
                        value={[failure.class, failure.message]
                            .filter(Boolean)
                            .join('\n')}
                        label="failure details"
                        size="xs"
                    />
                </div>
                <div className="flex max-w-[72ch] flex-col gap-1.5 type-body text-muted-foreground">
                    {serving && <p className="text-foreground">{serving}</p>}
                    {explanation ? (
                        <>
                            <p>{explanation.cause}</p>
                            {explanation.answer && (
                                <figure className="flex flex-col gap-1">
                                    <figcaption>The app answered:</figcaption>
                                    <blockquote className="rounded-md border bg-recessed px-2.5 py-1.5 type-mono-small break-words whitespace-pre-wrap text-foreground">
                                        {explanation.answer}
                                    </blockquote>
                                </figure>
                            )}
                            <p>{explanation.fix}</p>
                        </>
                    ) : (
                        <>
                            {failure.message && (
                                <p className="type-mono-small break-words whitespace-pre-wrap text-foreground">
                                    {failure.message.split('\n')[0]}
                                </p>
                            )}
                            <p>{failure.hint}</p>
                        </>
                    )}
                </div>
                {undo && <ChangedSettings detail={detail} undo={undo} />}
                <LogExcerpt
                    lines={excerpt}
                    errorLine={errorLine}
                    app={fromApp ? detail.deployment.serviceName : null}
                />
                {explanation?.memory && (
                    <MemoryUsers memory={explanation.memory} />
                )}
                {asksSecrets && (
                    <SecretsForm
                        detail={detail}
                        secrets={explanation.secrets}
                    />
                )}
                {((action && !asksSecrets) ||
                    undo ||
                    errorLine !== null ||
                    command ||
                    docs) && (
                    <div className="flex flex-wrap items-center gap-2 pt-1">
                        {action && !asksSecrets && (
                            <FixButton action={action} />
                        )}
                        {undo && (
                            <UndoChangeButton
                                detail={detail}
                                undo={undo}
                                primary={!action && !asksSecrets}
                            />
                        )}
                        {errorLine !== null && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => onJump(errorLine)}
                            >
                                Jump to line {errorLine}
                            </Button>
                        )}
                        {command && (
                            <span className="inline-flex items-center gap-1 rounded-md border bg-(--recessed) py-0.5 pr-0.5 pl-2.5">
                                <code className="type-mono-small">
                                    {command}
                                </code>
                                <CopyButton
                                    value={command}
                                    label="command"
                                    size="xs"
                                />
                            </span>
                        )}
                        {docs && (
                            <LearnMore
                                page={docs}
                                className="ml-1 type-small"
                            />
                        )}
                    </div>
                )}
            </div>
        </section>
    );
}

/** The lines that say why it failed, the error line marked. */
export function LogExcerpt({
    lines,
    errorLine,
    app,
    numbers = true,
}: {
    lines: QuotedLine[];
    errorLine: number | null;
    /** The app these lines are the last output of; null: lines around an error. */
    app: string | null;
    numbers?: boolean;
}) {
    if (lines.length === 0) {
        return null;
    }

    return (
        <figure className="flex min-w-0 flex-col gap-1">
            {app !== null && (
                <figcaption className="type-small text-muted-foreground">
                    Last output of {app}
                </figcaption>
            )}
            <pre
                aria-label={
                    app !== null
                        ? `Last output of ${app}`
                        : `Log around line ${errorLine ?? ''}`
                }
                className="rounded-lg border bg-recessed py-2 type-mono-small leading-5"
            >
                {lines.map((line) => {
                    const current = line.number === errorLine;

                    return (
                        <div
                            key={line.number}
                            className={cn(
                                'flex min-w-0',
                                current && 'bg-status-error-soft',
                            )}
                        >
                            {numbers && (
                                <span
                                    aria-hidden="true"
                                    className="w-12 shrink-0 pr-3 text-right text-muted-foreground select-none"
                                >
                                    {line.number}
                                </span>
                            )}
                            <span
                                className={cn(
                                    'min-w-0 flex-1 pr-4 [overflow-wrap:anywhere] whitespace-pre-wrap',
                                    !numbers && 'pr-3 pl-3',
                                    current
                                        ? 'text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {current && (
                                    <span className="sr-only">Error: </span>
                                )}
                                {line.text || ' '}
                            </span>
                        </div>
                    );
                })}
            </pre>
        </figure>
    );
}

/** The one-click fix of a known failure ({@link fixAction}). */
export function FixButton({ action }: { action: FixAction }) {
    const [pending, setPending] = useState(false);

    return action.href ? (
        <Button size="sm" asChild>
            <Link href={action.href}>{action.label}</Link>
        </Button>
    ) : (
        <Button
            size="sm"
            disabled={pending}
            onClick={() => {
                setPending(true);
                action.run(() => setPending(false));
            }}
        >
            {action.label}
        </Button>
    );
}

/** "512 MB", "1.5 GB" (PlacementFailed::mb). */
export function formatMb(mb: number): string {
    return mb >= 1024
        ? `${(Math.round((mb / 1024) * 10) / 10).toString()} GB`
        : `${mb} MB`;
}

/**
 * What uses the memory where the new version didn't fit (D118): the
 * biggest services on that server with a link each, "Hibernate" where
 * hibernation would free it (D115), and the server's page.
 */
export function MemoryUsers({
    memory,
}: {
    memory: App.Data.Deployments.MemoryUsageData;
}) {
    return (
        <div className="flex flex-col overflow-hidden rounded-lg border bg-recessed">
            <p className="px-3 pt-2.5 pb-1.5 type-small text-muted-foreground">
                Using the most memory on {memory.serverName}
            </p>
            {memory.users.length === 0 ? (
                <p className="px-3 pb-2.5 type-small text-muted-foreground">
                    No measurements from the last hour yet.
                </p>
            ) : (
                <ul className="flex flex-col">
                    {memory.users.map((user) => (
                        <li
                            key={user.href}
                            className="flex items-center gap-3 border-t px-3 py-2 first:border-t-0"
                        >
                            <span className="flex min-w-0 flex-1 flex-col">
                                <Link
                                    href={user.href}
                                    className="truncate type-label hover:underline"
                                >
                                    {user.name}
                                </Link>
                                <span className="truncate type-small text-muted-foreground">
                                    {user.projectName}, {user.environmentName}
                                </span>
                            </span>
                            {user.hibernateHref && (
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href={user.hibernateHref}>
                                        Hibernate
                                    </Link>
                                </Button>
                            )}
                            <span className="w-16 shrink-0 text-right type-small tabular-nums">
                                {formatMb(user.memoryMb)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex flex-wrap items-center justify-between gap-2 border-t px-3 py-2">
                <span className="type-small text-muted-foreground">
                    {memory.more > 0
                        ? `${memory.more} more ${memory.more === 1 ? 'service' : 'services'} on this server`
                        : `${formatMb(memory.freeMb)} free, one copy needs ${formatMb(memory.needMb)}`}
                </span>
                <Button variant="outline" size="sm" asChild>
                    <Link href={memory.serverHref}>
                        Open {memory.serverName}
                    </Link>
                </Button>
            </div>
        </div>
    );
}

/**
 * The secrets a deployment stopped for, asked right in the card (D118):
 * one field per name, saved as secret variables, then deployed.
 */
export function SecretsForm({
    detail,
    secrets,
}: {
    detail: Detail;
    secrets: App.Data.Protocol.V1.RequiredSecret[];
}) {
    const deployment = detail.deployment;
    const [values, setValues] = useState<Record<string, string>>({});
    const [pending, setPending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const filled = secrets.every((secret) => values[secret.name]?.trim());

    return (
        <form
            className="flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();

                if (!filled) {
                    return;
                }

                setPending(true);
                router.post(
                    provideSecrets({
                        project: deployment.projectId,
                        environment: deployment.environmentId,
                        deployment: deployment.id,
                    }).url,
                    { values },
                    {
                        preserveScroll: true,
                        onError: (errors) =>
                            setError(
                                Object.values(errors)[0] ??
                                    'Couldn’t save the secret.',
                            ),
                        onFinish: () => setPending(false),
                    },
                );
            }}
        >
            {secrets.map((secret) => {
                const id = `secret-${secret.name}`;

                return (
                    <div key={secret.name} className="flex flex-col gap-1.5">
                        <Label htmlFor={id} className="type-mono">
                            {secret.name}
                        </Label>
                        <Input
                            id={id}
                            type="password"
                            autoComplete="off"
                            spellCheck={false}
                            className="max-w-md font-mono"
                            value={values[secret.name] ?? ''}
                            onChange={(event) =>
                                setValues({
                                    ...values,
                                    [secret.name]: event.target.value,
                                })
                            }
                        />
                        {secret.reason && (
                            <p className="type-small text-muted-foreground">
                                {sentence(secret.reason)}
                            </p>
                        )}
                    </div>
                );
            })}
            {error && (
                <p role="alert" className="type-small text-status-error">
                    {error}
                </p>
            )}
            <div>
                <Button type="submit" size="sm" disabled={!filled || pending}>
                    Save and deploy
                </Button>
            </div>
        </form>
    );
}

/** Product names the catalogue's titles start with ("Rails can't read …"). */
const NAMES = new Set([
    'Rails',
    'Django',
    'Docker',
    'Java',
    'Phoenix',
    'Prisma',
    'Railpack',
    'Gunicorn',
    'Laravel',
    'Node',
]);

/** Lowercases a leading ordinary word; names such as BuildKit, GitHub or Rails keep their case. */
function lower(text: string): string {
    const first = /^[A-Za-z]+/.exec(text)?.[0] ?? '';

    return /^[A-Z](?![A-Za-z0-9]*[A-Z])[a-z]*\b/.test(text) && !NAMES.has(first)
        ? text.charAt(0).toLowerCase() + text.slice(1)
        : text;
}

/** "Build failed", "Health check failed" … the outcome before the explanation. */
export function failureVerb(
    failureClass: App.Enums.DeploymentFailureClass,
): string {
    switch (failureClass) {
        case 'plan_error':
        case 'build_error':
        case 'build_timeout':
            return 'Build failed';
        case 'release_error':
            return 'Release failed';
        case 'health_timeout':
        case 'port_mismatch':
            return 'Health check failed';
        case 'placement_error':
            return 'Not deployed';
        case 'runtime_error':
            return 'Start failed';
        case 'config_error':
            return 'Not deployed';
        default:
            return 'Deploy failed';
    }
}

/** A build's reason as one sentence: capitalised, one full stop. */
function sentence(text: string): string {
    const trimmed = text.trim().replace(/\.+$/, '');

    return `${trimmed.charAt(0).toUpperCase()}${trimmed.slice(1)}.`;
}
