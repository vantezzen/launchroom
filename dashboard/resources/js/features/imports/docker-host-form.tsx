import { router } from '@inertiajs/react';
import { Check, Lock, Server } from 'lucide-react';
import { useId } from 'react';
import { CopyButton } from '@/components/copy-button';
import { ScopeRows } from '@/components/patterns/scope-rows';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { Note } from './connect-form';

type DockerHost = App.Data.Imports.Pages.ImportDockerHostData;

/** "Dec 14" for the end of the server's switch. */
function day(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        month: 'short',
        day: 'numeric',
    });
}

/**
 * Step 2 for "A Docker host" (D143, docs/25 §2.6): pick one of the team's
 * servers. Reading it needs permission on the server itself; until the
 * server allows it, the step shows the command to run there and Check
 * again. What launchroom reads is listed as for a token.
 */
export function DockerHostForm({
    hosts,
    value,
    onChange,
    error,
}: {
    hosts: DockerHost[];
    value: string | null;
    onChange: (id: string) => void;
    error?: string;
}) {
    const name = useId();
    const selected = hosts.find((host) => host.id === value) ?? null;

    if (hosts.length === 0) {
        return (
            <Note tone="info">
                The team has no servers yet. Add the server the containers run
                on, then come back.
            </Note>
        );
    }

    return (
        <div className="flex flex-col gap-5">
            <div className="flex flex-col gap-2">
                <h2 className="type-heading">
                    Which server runs the containers?
                </h2>
                <div
                    role="radiogroup"
                    aria-label="Server"
                    className="flex flex-col overflow-hidden rounded-xl border bg-card"
                >
                    {hosts.map((host) => (
                        <label
                            key={host.id}
                            className={cn(
                                'flex cursor-pointer items-center gap-3 border-b px-4 py-3 transition-colors duration-fast last:border-b-0 hover:bg-hover',
                                'has-[:focus-visible]:bg-hover',
                                host.id === value && 'bg-hover',
                            )}
                        >
                            <input
                                type="radio"
                                name={name}
                                value={host.id}
                                checked={host.id === value}
                                onChange={() => onChange(host.id)}
                                className="sr-only"
                            />
                            <Server
                                aria-hidden="true"
                                className="size-4 shrink-0 text-muted-foreground"
                            />
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="truncate type-label">
                                    {host.name}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    {host.allowedUntil
                                        ? `Reading allowed until ${day(host.allowedUntil)}`
                                        : host.online
                                          ? 'Reading not allowed on the server yet'
                                          : 'Offline'}
                                </span>
                            </span>
                            {host.allowedUntil ? (
                                <Check
                                    aria-label="Reading allowed"
                                    className="size-4 shrink-0 text-status-ok"
                                />
                            ) : (
                                <Lock
                                    aria-label="Reading not allowed"
                                    className="size-4 shrink-0 text-muted-foreground"
                                />
                            )}
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'size-4 shrink-0 rounded-full border',
                                    host.id === value &&
                                        'border-[5px] border-foreground',
                                )}
                            />
                        </label>
                    ))}
                </div>
                {error && <Note tone="error">{error}</Note>}
            </div>

            {selected && !selected.allowedUntil && (
                <Permission host={selected} />
            )}

            <ScopeRows
                title="What launchroom reads"
                rows={[
                    {
                        id: 'containers',
                        label: 'Container settings and variables',
                        detail: 'Images, commands, ports, mounts and labels. Variable values travel encrypted for this import only.',
                    },
                    {
                        id: 'volumes',
                        label: 'Volume names and sizes, and networks',
                        detail: 'Not what is inside the volumes.',
                    },
                ]}
                footnote="Nothing on the server is changed, and launchroom's own containers are never read."
            />
        </div>
    );
}

/** The command that allows reading the server, and Check again. */
function Permission({ host }: { host: DockerHost }) {
    return (
        <section
            aria-label="Allow reading this server"
            className="flex flex-col gap-3 rounded-xl border bg-card p-4"
        >
            <div className="flex flex-col gap-1">
                <h3 className="type-label">
                    launchroom needs your permission to read {host.name}
                </h3>
                <p className="type-small text-muted-foreground">
                    {host.controlPlane
                        ? 'Run this in the launchroom folder on the server. Reading turns itself off after 7 days.'
                        : 'Run this on the server. It updates the server program and allows reading for 7 days.'}
                </p>
            </div>
            <span className="flex min-w-0 items-center gap-1 rounded-md border bg-recessed py-1 pr-1 pl-2.5">
                <code className="min-w-0 flex-1 type-mono-small [overflow-wrap:anywhere]">
                    {host.command}
                </code>
                <CopyButton value={host.command} label="command" size="xs" />
            </span>
            <div>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => router.reload({ only: ['dockerHosts'] })}
                >
                    Check again
                </Button>
            </div>
        </section>
    );
}
