import { Link } from '@inertiajs/react';
import { Ban } from 'lucide-react';
import { AttentionSummary } from '@/components/patterns/attention-summary';
import type { AttentionItem } from '@/components/patterns/attention-summary';
import { Callout } from '@/components/patterns/callout';
import { CopyValue } from '@/components/copy-value';
import { Button } from '@/components/ui/button';
import { LearnMore, useDocsUrl } from '@/components/settings/settings-card';
import { offlineAction, offlineFor } from '@/features/servers/format';
import { useNow } from '@/hooks/use-now';
import { replace as replaceRoute, tab } from '@/routes/servers';

type Server = App.Data.Servers.ServerDetailData;

/** The checks for a server that went quiet a short while ago. */
const CHECKS = [
    'Is the machine on, and does it have internet?',
    'Is Docker running on it?',
    'Did its address or firewall change? It only needs to reach this dashboard over HTTPS.',
];

/**
 * An offline server's Overview leads with what happened and what to do
 * (U36): how long it has been quiet, then the likely step first. Under a
 * day that is "What to check" and the command that starts it again; after
 * a day the machine is more likely gone, so Replace leads. Remove sits in
 * the Danger zone, one link away.
 */
export function OfflineCallout({
    server,
    command,
    canReplace,
}: {
    server: Server;
    /** The installer once more; null for people who can't change the server. */
    command: string | null;
    canReplace: boolean;
}) {
    const now = useNow(true, 30_000);
    const quiet = offlineFor(server.lastSeenAt, now);
    const action = offlineAction(server.lastSeenAt, now);
    const replaceFirst = action === 'replace' && canReplace;
    const settings = tab({ server: server.id, tab: 'settings' }).url;

    return (
        <Callout
            tone="error"
            title={
                quiet
                    ? `${server.name} hasn’t reported for ${quiet}`
                    : `${server.name} has never reported`
            }
            actions={
                <>
                    {canReplace && (
                        <Button
                            asChild
                            size="sm"
                            variant={replaceFirst ? 'default' : 'outline'}
                        >
                            <Link href={replaceRoute(server.id)}>
                                Replace server
                            </Link>
                        </Button>
                    )}
                    {server.canRevoke && (
                        <Button asChild size="sm" variant="ghost">
                            <Link href={`${settings}#danger`}>Remove</Link>
                        </Button>
                    )}
                </>
            }
        >
            <div className="flex flex-col gap-3">
                {replaceFirst ? (
                    <p>
                        If the machine is gone, replace it: another server takes
                        over its apps and its data comes back from backups. If
                        it’s still there, run this on it to start it again.
                    </p>
                ) : (
                    <>
                        <p>
                            Apps placed here keep running if the machine is on.
                            Check these, then run the command below on it.
                        </p>
                        <ol className="flex list-decimal flex-col gap-1 pl-4">
                            {CHECKS.map((check) => (
                                <li key={check}>{check}</li>
                            ))}
                        </ol>
                    </>
                )}
                {command !== null && (
                    <CopyValue value={command} label="command" />
                )}
            </div>
        </Callout>
    );
}

/** A revoked server's Overview: one sentence, no stale health or charts. */
export function RevokedNote({
    server,
    replacedBy,
}: {
    server: Server;
    replacedBy: string | null;
}) {
    return (
        <div className="flex items-start gap-3.5 rounded-xl border bg-card px-5 py-4 shadow-card">
            <span
                aria-hidden="true"
                className="flex size-7 shrink-0 items-center justify-center rounded-lg bg-recessed text-muted-foreground"
            >
                <Ban className="size-3.5" />
            </span>
            <div className="flex min-w-0 flex-col gap-0.5">
                <p className="type-body font-medium">
                    {replacedBy
                        ? `${replacedBy} took over from ${server.name}`
                        : `${server.name} was revoked`}
                </p>
                <p className="type-small text-muted-foreground">
                    Nothing runs here any more and its key no longer works. To
                    use the machine again, add it as a new server.
                </p>
            </div>
        </div>
    );
}

/**
 * What needs the owner on a server (U36), right under the hero: retired
 * volumes waiting for an OK and the role hints, as rows with their one
 * next step. Nothing renders while all is well.
 */
export function ServerAttention({
    server,
    retiredVolumes,
    hints,
}: {
    server: Server;
    retiredVolumes: App.Data.Servers.RetiredVolumeData[];
    hints: App.Data.Servers.RoleHintData[];
}) {
    const docsUrl = useDocsUrl();
    const settings = tab({ server: server.id, tab: 'settings' }).url;
    const waiting = retiredVolumes.filter(
        (volume) => volume.needsConfirmation && volume.status === 'retained',
    ).length;
    const items: AttentionItem[] = [];

    if (waiting > 0) {
        items.push({
            id: 'retired-volumes',
            tone: 'warning',
            title:
                waiting === 1
                    ? 'A retired volume needs your OK'
                    : `${waiting} retired volumes need your OK`,
            detail: 'Its database had backups, so it’s only deleted once you agree.',
            href: `${settings}#storage`,
        });
    }

    for (const hint of hints) {
        items.push({
            id: hint.id,
            tone: hint.tone === 'warning' ? 'warning' : 'info',
            title: hint.title,
            detail: hint.body,
            action:
                hint.docs !== null ? (
                    <LearnMore href={docsUrl(hint.docs)} />
                ) : undefined,
        });
    }

    return <AttentionSummary title="Needs a look" items={items} />;
}
