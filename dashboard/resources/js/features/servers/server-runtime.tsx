import { labels as wordsOf, vocabulary } from '@/lib/vocabulary';
import { useState } from 'react';
import { CopyValue } from '@/components/copy-value';
import { Button } from '@/components/ui/button';
import { Section } from '@/components/patterns/section';
import { Status, StatusIcon } from '@/components/status';
import type { StatusState } from '@/components/status';

type Runtime = App.Data.Servers.ServerRuntimeData;
type Row = App.Data.Servers.CapabilityRowData;
type Capability = App.Enums.Servers.RuntimeCapability;
type CapabilityState = App.Enums.Servers.CapabilityState;

/** Row labels, in display order. */
const labels: Record<Capability, string> = {
    dockerAccess: 'Server access',
    edgePorts: 'Public ports 80/443',
    clientAddresses: 'Visitor addresses',
    firewall: 'Network isolation',
    mesh: 'Private network',
    portDiscovery: 'Port detection',
    workloads: 'Apps',
    builds: 'Builds',
};

const order = Object.keys(labels) as Capability[];

const states: Record<CapabilityState, { state: StatusState; label: string }> = {
    full: { state: 'active', label: 'Works fully' },
    degraded: { state: 'warning', label: 'Limited' },
    unavailable: { state: 'failed', label: 'Unavailable' },
};

/** A capability's word: launchroom's own access is "Too broad" when it isn't narrowed, never "Limited". */
function stateOf(row: Row): { state: StatusState; label: string } {
    if (row.name === 'dockerAccess' && row.state === 'degraded') {
        return { state: 'warning', label: 'Too broad' };
    }

    return states[row.state];
}

/** What a limited capability means for the apps (the warning callout). */
const consequences: Record<Capability, string> = {
    dockerAccess:
        'launchroom has more access to this server than it needs. Run this on the server, in the folder you installed it from, to narrow it.',
    edgePorts:
        'Ports 80 and 443 can’t be opened directly, so public traffic may not reach this server.',
    clientAddresses:
        'Apps see the server’s own address instead of their visitors’ addresses.',
    firewall:
        'The private network’s firewall is limited, so environments on this server are not fully isolated from each other.',
    mesh: 'The private network to your other servers is limited.',
    portDiscovery:
        'launchroom can’t detect which port an app listens on. Set the port in the service’s settings.',
    workloads:
        'Apps here can’t be reached from your other servers, so this server only builds.',
    builds: 'Ubuntu’s user-namespace restriction stops builds here. Run the launchroom installer on this server again and allow launchroom’s build profile, or run the command below.',
};

const engines = wordsOf(vocabulary.Servers.DockerEngine);

/** "OrbStack on macOS", "Rootless Docker", "Docker" (Network → Connection). */
export function runtimeTitle(runtime: Runtime): string {
    if (runtime.docker === 'rootless') {
        return 'Rootless Docker';
    }

    const engine = engines[runtime.engine ?? 'docker-engine'];

    return runtime.hostOs === 'darwin' ? `${engine} on macOS` : engine;
}

/**
 * What launchroom can do on the server (D49) on the Network tab, as a
 * summary that is never greener than its worst row (U36): "7 of 8 work
 * fully, 1 needs a look", the rows that need a look with what it means
 * and the one fix, the rest behind "Show all 8". How the engine runs is
 * under Technical details.
 */
export function ServerRuntime({
    runtime,
    capabilities: rows,
    fixCommand = null,
}: {
    runtime: Runtime | null;
    capabilities: Row[];
    /** The installer once more, which narrows launchroom's access (null without the right). */
    fixCommand?: string | null;
}) {
    const [all, setAll] = useState(false);

    if (runtime === null) {
        return (
            <Section title="What this server can do">
                <div className="rounded-xl border bg-card px-6 py-5 shadow-card">
                    <p className="type-body text-muted-foreground">
                        Reported once the server checks in.
                    </p>
                </div>
            </Section>
        );
    }

    const rootless = runtime.docker === 'rootless';
    const mac = runtime.hostOs === 'darwin';
    const capabilities = [...rows].sort(
        (a, b) => order.indexOf(a.name) - order.indexOf(b.name),
    );
    const limited = capabilities.filter((c) => c.state !== 'full');
    const full = capabilities.length - limited.length;
    const shown = all ? capabilities : limited;
    const summary =
        capabilities.length === 0
            ? 'No capabilities reported yet.'
            : limited.length === 0
              ? `All ${capabilities.length} work fully.`
              : `${full} of ${capabilities.length} work fully, ${limited.length} ${limited.length === 1 ? 'needs' : 'need'} a look.`;
    const why = rootless
        ? 'Rootless mode limits some features on this server.'
        : mac
          ? 'Apps run in a Linux VM on this Mac, which limits some features.'
          : null;

    return (
        <Section title="What this server can do">
            <div className="overflow-hidden rounded-xl border bg-card shadow-card">
                <div className="flex flex-wrap items-center gap-3 px-6 py-4">
                    <StatusIcon
                        state={
                            limited.some((c) => c.state === 'unavailable')
                                ? 'failed'
                                : limited.length > 0
                                  ? 'warning'
                                  : 'active'
                        }
                    />
                    <span className="flex min-w-0 flex-1 flex-col">
                        <span className="type-body font-medium">{summary}</span>
                        {why && limited.length > 0 && (
                            <span className="type-small text-muted-foreground">
                                {why}
                            </span>
                        )}
                    </span>
                    {capabilities.length > limited.length && (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setAll((value) => !value)}
                            aria-expanded={all}
                        >
                            {all
                                ? 'Show less'
                                : `Show all ${capabilities.length}`}
                        </Button>
                    )}
                </div>
                {shown.length > 0 && (
                    <ul className="divide-y border-t">
                        {shown.map((capability) => {
                            const state = stateOf(capability);
                            const needsLook = capability.state !== 'full';
                            const access = capability.name === 'dockerAccess';

                            return (
                                <li
                                    key={capability.name}
                                    className="flex flex-col gap-2 px-6 py-3.5"
                                >
                                    <div className="flex items-start justify-between gap-4">
                                        <div className="flex min-w-0 flex-col gap-0.5">
                                            <p className="type-body">
                                                {labels[capability.name]}
                                            </p>
                                            <p className="type-small break-words text-muted-foreground">
                                                {needsLook
                                                    ? consequences[
                                                          capability.name
                                                      ]
                                                    : capability.explanation}
                                            </p>
                                            {needsLook &&
                                                !access &&
                                                capability.explanation && (
                                                    <p className="type-small break-words text-muted-foreground">
                                                        {capability.explanation}
                                                    </p>
                                                )}
                                        </div>
                                        <Status
                                            state={state.state}
                                            label={state.label}
                                            className="shrink-0"
                                        />
                                    </div>
                                    {needsLook && access && fixCommand && (
                                        <CopyValue
                                            value={fixCommand}
                                            label="command"
                                        />
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </Section>
    );
}
