import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { DeviceImage } from '@/components/devices/device-image';
import { LearnMore } from '@/components/patterns/learn-more';
import { LiveWait } from '@/components/patterns/live-wait';
import { Button } from '@/components/ui/button';
import { create } from '@/routes/servers';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { InstallCommand, machine as findMachine } from './add-server';
import type { Machine } from './add-server';

/** The server command per platform: Linux through sudo, a Mac as its user (D116). */
export type ServerCommands = { linux: string; mac: string };

type Platform = keyof ServerCommands;

/** What to have ready before the command, per platform. */
const BEFORE: Record<Platform, ReactNode[]> = {
    linux: [
        <>
            Log in to the server, for example with{' '}
            <code className="type-mono-small text-foreground">
                ssh root@your-server-ip
            </code>{' '}
            or your provider’s web console.
        </>,
        'Ubuntu and Debian are ready as they are. On other Linux, install Docker Engine 24 or newer first.',
    ],
    mac: [
        'Start OrbStack, Colima or Docker Desktop. With Docker Desktop the Mac builds, but doesn’t run apps.',
        'Run the command in Terminal, without sudo.',
    ],
};

function Steps({ items }: { items: ReactNode[] }) {
    return (
        <ol className="flex flex-col gap-2">
            {items.map((item, index) => (
                <li key={index} className="flex gap-2.5 type-small">
                    <span
                        aria-hidden="true"
                        className="flex size-5 shrink-0 items-center justify-center rounded-full bg-hover text-[11px] text-muted-foreground tabular-nums"
                    >
                        {index + 1}
                    </span>
                    <span className="pt-0.5 text-muted-foreground">{item}</span>
                </li>
            ))}
        </ol>
    );
}

/**
 * Add server, step 3 (flows §10, D116): the command for the kind of
 * machine (Linux or Mac, switchable, like a tunnel setup's OS chips), what
 * to have ready, what the command does, then a live wait under it.
 */
export function ConnectStep({
    commands,
    machine,
    expiresAt,
    controlPlaneUrl,
    waitSeconds = 180,
}: {
    /** Null once shown: the token is only sent on the first view. */
    commands: ServerCommands | null;
    machine: Machine | null;
    expiresAt: string;
    controlPlaneUrl: string;
    /** When the "not connecting?" path shows. */
    waitSeconds?: number;
}) {
    const [platform, setPlatform] = useState<Platform>(
        machine === 'mac' ? 'mac' : 'linux',
    );
    const picked = findMachine(machine);
    const expires = new Date(expiresAt).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });

    return (
        <>
            <div className="flex flex-col gap-1">
                <h2 className="type-heading">Run this on your server</h2>
                <p className="type-small text-muted-foreground">
                    {commands
                        ? `Paste it into a terminal on the server. It works once, until ${expires}.`
                        : 'The command was shown once. If you lost it, get a new one.'}
                </p>
            </div>

            {commands ? (
                <Tabs
                    value={platform}
                    onValueChange={(value) => setPlatform(value as Platform)}
                    className="gap-5"
                >
                    <TabsList aria-label="The server runs">
                        <TabsTrigger value="linux" className="px-4">
                            Linux
                        </TabsTrigger>
                        <TabsTrigger value="mac" className="px-4">
                            Mac
                        </TabsTrigger>
                    </TabsList>
                    {(['linux', 'mac'] as const).map((p) => (
                        <TabsContent
                            key={p}
                            value={p}
                            className="flex flex-col gap-4"
                        >
                            <Steps items={BEFORE[p]} />
                            <InstallCommand command={commands[p]} />
                            <p className="type-small text-muted-foreground">
                                It installs what’s missing, connects out to this
                                dashboard and takes 1 to 3 minutes. Nothing
                                needs to be opened in a firewall.
                            </p>
                        </TabsContent>
                    ))}
                </Tabs>
            ) : (
                <div>
                    <Button asChild variant="outline">
                        <Link href={create()}>Get a new command</Link>
                    </Button>
                </div>
            )}

            <LiveWait
                media={
                    <DeviceImage
                        device={picked?.device ?? 'unknown'}
                        status="pending"
                        size={180}
                    />
                }
                status="Waiting for your server…"
                hint="This page updates automatically as soon as the server connects."
                timeoutSeconds={waitSeconds}
                fallback={
                    <span className="flex max-w-[52ch] flex-col items-center gap-1">
                        <span>
                            Not connecting? Check the command’s output on the
                            server. The server needs to reach{' '}
                            <span className="type-mono-small text-foreground">
                                {controlPlaneUrl}
                            </span>{' '}
                            over HTTPS.
                        </span>
                        <LearnMore page="troubleshooting/install#a-server-doesnt-connect">
                            What to check
                        </LearnMore>
                    </span>
                }
            />
        </>
    );
}

/** The command expired before a server used it. */
export function ExpiredCommand({ machine }: { machine: Machine | null }) {
    const picked = findMachine(machine);

    return (
        <div className="flex flex-col items-center gap-4 rounded-xl bg-recessed px-6 py-8 text-center">
            <DeviceImage
                device={picked?.device ?? 'unknown'}
                status="offline"
                size={160}
            />
            <div className="flex flex-col items-center gap-1">
                <p className="type-label">This command expired</p>
                <p className="max-w-[48ch] type-small text-muted-foreground">
                    No server used it in time. Getting a new one takes a few
                    seconds.
                </p>
            </div>
            <Button asChild>
                <Link
                    href={create(
                        machine
                            ? { query: { machine, step: 'roles' } }
                            : undefined,
                    )}
                >
                    Get a new command
                </Link>
            </Button>
        </div>
    );
}
