import { Link, router } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { CopyValue } from '@/components/copy-value';
import { MetaLine } from '@/components/patterns/meta-line';
import { Logo } from '@/components/logo';
import { Status } from '@/components/status';
import type { StatusState } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { DisconnectMenu } from '@/features/git/disconnect-menu';
import { providerLogo } from '@/features/git/providers';
import { edit } from '@/routes/git';
import { destroy } from '@/routes/git/connections';
import { requestJson, RequestFailed } from '@/lib/http';
import { recheck, webhook } from '@/routes/git/servers';
import { vocabulary } from '@/lib/vocabulary';

/**
 * A plain git server reached over SSH: only those pin a host key and use a
 * deploy key (the server's rule: `PlainGitProvider`, `ssh://` URLs). HTTPS
 * connections, such as public repositories imported by URL, have neither.
 */
export function usesSsh(connection: App.Data.Git.GitConnectionData): boolean {
    return connection.provider === 'git' && connection.url.startsWith('ssh://');
}

/** An SSH connection whose host key someone has to check before builds run. */
export function needsHostKeyCheck(
    connection: App.Data.Git.GitConnectionData,
): boolean {
    return (
        usesSsh(connection) &&
        (connection.status === 'pending' || !connection.hostKeysConfirmed)
    );
}

function health(connection: App.Data.Git.GitConnectionData): {
    state: StatusState;
    label: string;
} {
    switch (connection.status) {
        case 'needs_reauth':
            return {
                state: 'warning',
                label: vocabulary.Git.GitConnectionStatus.needs_reauth.label,
            };
        case 'pending':
            return {
                state: 'idle',
                label: usesSsh(connection)
                    ? 'Waiting for you to check the host key and add the deploy key'
                    : connection.provider === 'git'
                      ? 'Not finished yet'
                      : 'Not finished: sign in to connect',
            };
        default:
            if (usesSsh(connection) && !connection.hostKeysConfirmed) {
                return {
                    state: 'warning',
                    label: 'Host key changed: check it so builds can continue',
                };
            }

            if (connection.webhooksHealthy) {
                return { state: 'active', label: 'Pushes arrive right away' };
            }

            return connection.lastWebhookAt !== null
                ? {
                      state: 'warning',
                      label: 'A push didn’t arrive by webhook: checking every minute',
                  }
                : { state: 'idle', label: 'Checking for pushes every minute' };
    }
}

/**
 * One GitLab, Gitea/Forgejo or plain git connection (docs/19 §4): logo,
 * name, where it is, one health line and the one action that matters now.
 */
/** The one action a connection needs now, if any (the page gives one of them the primary button). */
export function needsAction(
    connection: App.Data.Git.GitConnectionData,
): boolean {
    return (
        connection.canManage &&
        (connection.status === 'needs_reauth' ||
            (connection.status === 'pending' &&
                connection.provider !== 'git') ||
            needsHostKeyCheck(connection))
    );
}

export function GitConnectionCard({
    connection,
    onSignInAgain,
    primary = false,
    explainWebhook = true,
}: {
    connection: App.Data.Git.GitConnectionData;
    onSignInAgain: (connection: App.Data.Git.GitConnectionData) => void;
    /** One primary button per page (design-system §6): the first card that needs attention. */
    primary?: boolean;
    /** The poll-webhook sentence shows once on the page, on the first plain git card. */
    explainWebhook?: boolean;
}) {
    const actionVariant = primary ? 'default' : 'outline';
    const line = health(connection);
    const plain = connection.provider === 'git';
    const ssh = usesSsh(connection);
    const shown = plain ? connection.name : connection.serverLabel;
    const repos = `${connection.repositoriesCount} ${connection.repositoriesCount === 1 ? 'repository' : 'repositories'}`;

    return (
        <section
            aria-labelledby={connection.id}
            className="overflow-hidden rounded-xl border bg-card shadow-card"
        >
            <div className="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex min-w-0 items-center gap-4">
                    <Logo
                        kind={providerLogo(connection.serverKind)}
                        size={44}
                        decorative
                    />
                    <div className="flex min-w-0 flex-col gap-1">
                        <h3
                            id={connection.id}
                            className="truncate type-heading"
                        >
                            {plain ? connection.name : connection.serverLabel}
                        </h3>
                        <p className="truncate type-small text-muted-foreground">
                            {plain ? (
                                <span className="type-mono-small">
                                    {connection.url}
                                </span>
                            ) : (
                                <MetaLine>
                                    {connection.host}
                                    {connection.accountLogin !== null &&
                                        `Signed in as ${connection.accountLogin}`}
                                    {connection.status === 'active' &&
                                        `${repos} seen`}
                                </MetaLine>
                            )}
                        </p>
                    </div>
                </div>
                {connection.canManage && (
                    <div className="flex shrink-0 items-center gap-2">
                        {(connection.status === 'needs_reauth' ||
                            (connection.status === 'pending' && !plain)) && (
                            <Button
                                size="sm"
                                variant={actionVariant}
                                onClick={() => onSignInAgain(connection)}
                            >
                                {connection.status === 'pending'
                                    ? 'Continue'
                                    : 'Sign in again'}
                            </Button>
                        )}
                        {needsHostKeyCheck(connection) && (
                            <Button size="sm" variant={actionVariant} asChild>
                                <Link
                                    href={
                                        edit({
                                            query: { setup: connection.id },
                                        }).url
                                    }
                                    preserveScroll
                                >
                                    Continue setup
                                </Link>
                            </Button>
                        )}
                        {ssh &&
                            connection.status === 'active' &&
                            connection.hostKeysConfirmed && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        router.post(
                                            recheck(connection.id).url,
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <RefreshCw aria-hidden="true" />
                                    Check host key again
                                </Button>
                            )}
                        <DisconnectMenu
                            name={shown}
                            label={
                                connection.status === 'pending'
                                    ? 'Remove setup…'
                                    : 'Disconnect…'
                            }
                            title={
                                connection.status === 'pending'
                                    ? `Remove ${shown}?`
                                    : `Disconnect ${shown}?`
                            }
                            consequence={
                                connection.status === 'pending'
                                    ? 'Its setup was never finished, so nothing uses it yet.'
                                    : plain
                                      ? 'Services from it stop receiving pushes and can’t build until it is connected again. launchroom deletes the deploy key and the pinned host key, so remove the deploy key from the git server too.'
                                      : `Services from it stop receiving pushes and can’t build until it is connected again. launchroom deletes its token and the webhooks it added on ${connection.host}.`
                            }
                            confirmLabel={
                                connection.status === 'pending'
                                    ? 'Remove'
                                    : 'Disconnect'
                            }
                            url={destroy(connection.id).url}
                        />
                    </div>
                )}
            </div>
            <div className="flex flex-col gap-0.5 border-t bg-recessed px-5 py-3">
                <Status state={line.state} label={line.label} />
                {connection.status === 'active' &&
                    connection.lastWebhookAt !== null && (
                        <p className="pl-5 type-small text-muted-foreground">
                            Last delivery{' '}
                            <TimeAgo value={connection.lastWebhookAt} />
                        </p>
                    )}
                {connection.status !== 'active' &&
                    connection.statusReason !== null && (
                        <p className="pl-5 type-small text-muted-foreground">
                            {connection.statusReason}
                        </p>
                    )}
            </div>
            {connection.provider === 'git' &&
                connection.status === 'active' &&
                connection.canManage && (
                    <PollWebhook id={connection.id} explain={explainWebhook} />
                )}
        </section>
    );
}

type WebhookDetails = { url: string; header: string; secret: string };

/**
 * The optional "poll now" webhook of a plain git server (docs/19 §4.2): the
 * secret is fetched on request (audited), never part of the page.
 */
function PollWebhook({ id, explain }: { id: string; explain: boolean }) {
    const [details, setDetails] = useState<WebhookDetails | null>(null);
    const [error, setError] = useState<string | null>(null);

    async function reveal() {
        try {
            setError(null);
            setDetails(
                await requestJson<WebhookDetails>('post', webhook(id).url),
            );
        } catch (e) {
            setError(e instanceof RequestFailed ? e.message : 'Try again.');
        }
    }

    if (details === null) {
        return (
            <div className="flex flex-wrap items-center gap-3 border-t px-5 py-3">
                {explain && (
                    <p className="type-small text-muted-foreground">
                        Let your git server notify launchroom after each push
                        instead of waiting for the next check.
                    </p>
                )}
                <Button variant="ghost" size="sm" onClick={reveal}>
                    Set up a webhook
                </Button>
                {error !== null && (
                    <p className="type-small text-destructive">{error}</p>
                )}
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-2 border-t px-5 py-4">
            <p className="type-small text-muted-foreground">
                POST anything to this URL with{' '}
                <code className="font-mono">
                    {details.header}: sha256=&lt;HMAC-SHA256 of the body&gt;
                </code>{' '}
                (<code className="font-mono">X-Hub-Signature-256</code> works
                too). launchroom then checks the branches right away.
            </p>
            <CopyValue value={details.url} label="webhook URL" />
            <CopyValue value={details.secret} label="webhook secret" />
        </div>
    );
}
