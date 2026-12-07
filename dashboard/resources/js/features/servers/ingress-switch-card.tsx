import { Form } from '@inertiajs/react';
import { ConfirmAction } from '@/components/confirm-action';
import { CopyValue } from '@/components/copy-value';
import { Callout } from '@/components/patterns/callout';
import { Section } from '@/components/patterns/section';
import { Status, StatusPill } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { CommandText } from '@/features/servers/server-notices';
import { vocabulary } from '@/lib/vocabulary';
import { destroy, store } from '@/routes/servers/ingress-switch';

type View = App.Data.Servers.IngressSwitchViewData;
type Platform = App.Enums.Servers.SideBySidePlatform;
type Port = App.Data.Ingress.StandbyPortData;

type Steps = {
    /** How to stop the old proxy, in the old platform. */
    stop: string;
    stopCommand?: string;
    /** How to start it again after Switch back. */
    start: string;
    startCommand?: string;
    note?: string;
};

/**
 * Each platform's own way to stop and start its proxy (V5, p3h-design
 * §1.4). launchroom shows them and never runs them.
 */
function stepsFor(platform: Platform, ports: Port[]): Steps {
    switch (platform) {
        case 'dokploy':
            return {
                stop: 'Dokploy runs its proxy as the container dokploy-traefik. Keep it from starting again after a reboot, then stop it:',
                stopCommand:
                    'sudo docker update --restart=no dokploy-traefik && sudo docker stop dokploy-traefik',
                start: 'Start Dokploy’s proxy again, after Switch back, and let it start after a reboot:',
                startCommand:
                    'sudo docker update --restart=always dokploy-traefik && sudo docker start dokploy-traefik',
                note: 'Dokploy’s panel keeps working on port 3000. Don’t save Traefik settings in Dokploy afterwards: that creates its proxy again and takes the ports back.',
            };
        case 'coolify':
            return {
                stop: 'In Coolify, open Servers, then this server, then Proxy, and press Stop. Coolify then leaves it stopped, also after a reboot.',
                start: 'In Coolify, open Servers, then this server, then Proxy, and press Start.',
                note: 'Coolify’s panel keeps working on port 8000. Restarting the proxy, uploading a certificate or turning on traffic analytics in Coolify starts its proxy again.',
            };
        case 'caprover':
            return {
                stop: 'CapRover runs its proxy as the swarm service captain-nginx. Scale it to zero:',
                stopCommand: 'sudo docker service scale captain-nginx=0',
                start: 'Scale CapRover’s proxy back up:',
                startCommand: 'sudo docker service scale captain-nginx=1',
                note: 'CapRover leaves its proxy at zero, also after a restart. Its own panel then stops working after the next restart of CapRover or the server, until you scale the proxy back up. Move your apps before you stop it.',
            };
        case 'easypanel':
            return {
                stop: 'Easypanel runs its proxy as a swarm service, usually traefik (`sudo docker service ls` lists them). Scale it to zero:',
                stopCommand: 'sudo docker service scale traefik=0',
                start: 'Scale Easypanel’s proxy back up:',
                startCommand: 'sudo docker service scale traefik=1',
                note: 'Not checked on a running Easypanel yet. Look at the service list before you scale anything.',
            };
        default: {
            const busy = ports
                .filter((port) => !port.free)
                .map(
                    (port) =>
                        `port ${port.port} (${port.process ?? 'another program'})`,
                );

            return {
                stop:
                    busy.length > 0
                        ? `Stop the program that holds ${busy.join(' and ')}, and keep it from starting by itself. For a container: \`sudo docker update --restart=no NAME && sudo docker stop NAME\`.`
                        : 'Stop the program that held ports 80 and 443, and keep it from starting by itself.',
                start: 'Start that program again.',
            };
        }
    }
}

const PLATFORMS: Platform[] = [
    'dokploy',
    'coolify',
    'caprover',
    'easypanel',
    'other',
];

function PortRow({ port }: { port: Port }) {
    return port.free ? (
        <Status state="active" label={`Port ${port.port} is free`} />
    ) : (
        <Status
            state="warning"
            label={`Port ${port.port} is in use`}
            detail={port.process ? `by ${port.process}` : undefined}
        />
    );
}

function PlatformSteps({
    platform,
    ports,
    kind,
}: {
    platform: Platform;
    ports: Port[];
    kind: 'stop' | 'start';
}) {
    const steps = stepsFor(platform, ports);
    const command = kind === 'stop' ? steps.stopCommand : steps.startCommand;

    return (
        <div className="flex flex-col gap-2 type-small text-muted-foreground">
            <p>
                <CommandText
                    text={kind === 'stop' ? steps.stop : steps.start}
                />
            </p>
            {command && <CopyValue value={command} label="command" />}
            {kind === 'stop' && steps.note && <p>{steps.note}</p>}
        </div>
    );
}

/**
 * "Switch this server" (D141, docs/05 §4.2): a server installed beside
 * another platform's proxy. The owner stops the old proxy in the old
 * platform (launchroom never does), Switch now takes ports 80 and 443 once
 * both are free and a signed check confirms launchroom answers; Switch back
 * returns to standby for a week after.
 */
export function IngressSwitchCard({
    serverId,
    view,
}: {
    serverId: string;
    view: View;
}) {
    const mode = vocabulary.Servers.ServerIngressMode[view.status];
    const platform: Platform = view.platform ?? 'other';
    const start = stepsFor(platform, view.ports);

    return (
        <Section
            title="Switch this server"
            actions={<StatusPill state={mode.tone} label={mode.label} />}
        >
            {view.status === 'standby' && view.lastError && (
                <Callout tone="error" title="The switch didn’t hold">
                    {view.lastError} launchroom went back beside the old proxy.
                    Start it again if your apps need it meanwhile.
                </Callout>
            )}

            {view.status === 'standby' && (
                <div className="flex flex-col gap-5 rounded-xl border bg-card px-4 py-4">
                    <p className="type-body text-muted-foreground">
                        launchroom runs beside your old proxy and serves nothing
                        publicly yet. Move your apps, then stop the old proxy
                        and switch. Every domain on this server moves at once.
                    </p>

                    <Tabs defaultValue={platform} className="gap-3">
                        <div className="-mx-1 overflow-x-auto px-1 pb-1">
                            <TabsList aria-label="Old platform">
                                {PLATFORMS.map((p) => (
                                    <TabsTrigger key={p} value={p}>
                                        {
                                            vocabulary.Servers
                                                .SideBySidePlatform[p].label
                                        }
                                    </TabsTrigger>
                                ))}
                            </TabsList>
                        </div>
                        {PLATFORMS.map((p) => (
                            <TabsContent key={p} value={p}>
                                <PlatformSteps
                                    platform={p}
                                    ports={view.ports}
                                    kind="stop"
                                />
                            </TabsContent>
                        ))}
                    </Tabs>

                    <div className="flex flex-col gap-1.5">
                        {view.ports.length > 0 ? (
                            view.ports.map((port) => (
                                <PortRow key={port.port} port={port} />
                            ))
                        ) : (
                            <Status
                                state="idle"
                                label="Waiting for this server to report ports 80 and 443"
                            />
                        )}
                        <Status
                            state={
                                view.certificatesTotal > 0 &&
                                view.certificatesReady ===
                                    view.certificatesTotal
                                    ? 'active'
                                    : 'idle'
                            }
                            label={`Certificates ready: ${view.certificatesReady} of ${view.certificatesTotal}`}
                        />
                    </div>

                    <div className="flex flex-col gap-2 type-small text-muted-foreground">
                        {view.dnsProvider ? (
                            <p>
                                Certificates come through your DNS provider
                                before the switch, so HTTPS works the moment you
                                switch.
                            </p>
                        ) : (
                            <p>
                                Without a DNS provider, certificates are
                                requested right after the switch, a few seconds
                                per domain.
                            </p>
                        )}
                        <p>
                            Let’s Encrypt issues at most 50 new certificates per
                            registered domain each week.
                            {view.crowdedDomain &&
                                ` ${view.crowdedDomain} has ${view.crowdedHosts} hosts here: add a DNS provider first, so they are issued over several days before you switch.`}
                        </p>
                        {view.swarm !== null && view.swarm !== 'inactive' && (
                            <p>
                                This server is part of a Docker swarm.
                                launchroom runs beside it and never changes it.
                            </p>
                        )}
                        <p>
                            After a reboot, whichever proxy starts first takes
                            the ports, so keep the old one from starting by
                            itself.
                        </p>
                    </div>

                    {view.canSwitch && (
                        <Form
                            {...store.form(serverId)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <div className="flex flex-wrap items-center gap-3">
                                    <Button
                                        type="submit"
                                        disabled={!view.portsFree || processing}
                                    >
                                        {processing && <Spinner />}
                                        Switch now
                                    </Button>
                                    {!view.portsFree && (
                                        <span className="type-small text-muted-foreground">
                                            Possible once ports 80 and 443 are
                                            free.
                                        </span>
                                    )}
                                </div>
                            )}
                        </Form>
                    )}
                </div>
            )}

            {view.status === 'switching' && (
                <div className="flex flex-col gap-3 rounded-xl border bg-card px-4 py-4">
                    <Status
                        state="progress"
                        label="Checking that launchroom answers on ports 80 and 443"
                    />
                    {view.canSwitch && (
                        <Form
                            {...destroy.form(serverId)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="secondary"
                                    className="w-fit"
                                    disabled={processing}
                                >
                                    Cancel
                                </Button>
                            )}
                        </Form>
                    )}
                </div>
            )}

            {view.status === 'public' && (
                <div className="flex flex-col gap-3 rounded-xl border bg-card px-4 py-4">
                    <p className="type-body text-muted-foreground">
                        launchroom serves ports 80 and 443 on this server. When
                        everything works, remove the old platform. If it runs a
                        Docker swarm only for itself,{' '}
                        <code className="type-mono-small text-foreground">
                            docker swarm leave --force
                        </code>{' '}
                        removes its services and networks; launchroom doesn’t
                        need the swarm.
                    </p>
                    {view.canSwitch && (
                        <div>
                            <ConfirmAction
                                trigger="Switch back"
                                title="Switch back to the old proxy?"
                                description={
                                    <span className="flex flex-col gap-2">
                                        <span>
                                            launchroom leaves ports 80 and 443
                                            within a minute. Then start the old
                                            proxy again: {start.start}
                                        </span>
                                        {start.startCommand && (
                                            <code className="type-mono-small break-all text-foreground">
                                                {start.startCommand}
                                            </code>
                                        )}
                                    </span>
                                }
                                confirmLabel="Switch back"
                                form={destroy.form(serverId)}
                            />
                        </div>
                    )}
                </div>
            )}
        </Section>
    );
}
