import { Form, Head, Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/confirm-action';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { OptionCards } from '@/components/patterns/option-cards';
import { Section } from '@/components/patterns/section';
import { Status, StatusIcon, StatusPill } from '@/components/status';
import type { StatusState } from '@/components/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { AppDomainsSettings } from '@/features/domains/app-domains-settings';
import { Callout } from '@/components/patterns/callout';
import { ErrorDetails } from '@/features/servers/error-details';
import {
    MeshStatus,
    meshModeLabels,
    pathLabels,
} from '@/features/servers/mesh-status';
import { meshProblem, storageDegraded } from '@/features/servers/problems';
import { cn } from '@/lib/utils';
import { show as serverPage, tab as serverTab } from '@/routes/servers';
import { destroy, verify, update } from '@/routes/servers/ingress/dns';
import { update as updateEdge } from '@/routes/servers/ingress/edges';
import { enable, ownTailscale } from '@/routes/servers/mesh';
import { formatLatency, shortAge, listNames } from '@/lib/format';
import { CopyButton } from '@/components/copy-button';
import { DeviceImage } from '@/components/devices/device-image';
import {
    useDocsUrl,
    LearnMore,
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import SettingsLayout from '@/features/settings/settings-layout';

type Props = {
    mesh: App.Data.Servers.MeshOverviewData;
    /** Network storage that stops answering once servers share the private network. */
    losesStorage?: string[];
    members: App.Data.Settings.NetworkMemberData[];
    meshLinks?: App.Data.Servers.MeshLinkData[];
    recommendedPolicy: string;
    tags: string[];
    ingress: App.Data.Ingress.IngressSettingsData;
    appsDomain: App.Data.Domains.AppsDomainSetupData;
    errors?: Record<string, string>;
};

type Mode = App.Enums.Mesh.MeshMode;

const routeStates: Record<string, { state: StatusState; label: string }> = {
    applied: { state: 'active', label: 'Routes applied' },
    pending: { state: 'progress', label: 'Applying routes' },
    failed: { state: 'failed', label: 'Routes not applied' },
};

const storageStates: Record<string, { state: StatusState; label: string }> = {
    local: { state: 'idle', label: 'Keeps its own certificates' },
    shared: { state: 'active', label: 'Shares certificates' },
    degraded: { state: 'warning', label: 'Serving a local copy' },
};

type Member = App.Data.Settings.NetworkMemberData;

/** The measured link between a server and the dashboard's server, if any. */
function linkToDashboard(
    member: Member,
    members: Member[],
    links: App.Data.Servers.MeshLinkData[],
): App.Data.Servers.MeshLinkData | null {
    const home = members.find((m) => m.isControlPlane);

    if (!home || home.id === member.id) {
        return null;
    }

    return (
        links.find(
            (l) =>
                (l.from === member.id && l.to === home.id) ||
                (l.to === member.id && l.from === home.id),
        ) ?? null
    );
}

/**
 * One server on the private network: its picture and name (to its
 * Network tab), the state, how it reaches the dashboard's server with the
 * round trip, and its address to copy.
 */
function NetworkMember({
    member,
    link,
}: {
    member: Member;
    link: App.Data.Servers.MeshLinkData | null;
}) {
    const path = link
        ? [
              `${pathLabels[link.path]}${link.path === 'relay' && link.relay ? ` via ${link.relay}` : ''}`,
              link.latencyMs !== null ? formatLatency(link.latencyMs) : null,
          ]
              .filter(Boolean)
              .join(', ')
        : null;

    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3.5">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg border bg-recessed">
                <DeviceImage
                    device={member.device}
                    status={member.online ? 'online' : 'offline'}
                    size={36}
                />
            </span>
            <span className="flex min-w-0 flex-1 flex-col">
                <Link
                    href={serverTab({ server: member.id, tab: 'network' })}
                    className="truncate type-body font-medium hover:underline"
                >
                    {member.name}
                </Link>
                <span className="flex flex-wrap items-center gap-x-2 type-small text-muted-foreground">
                    {member.mesh.ip ? (
                        <span className="inline-flex items-center gap-0.5">
                            <span className="type-mono-small">
                                {member.mesh.ip}
                            </span>
                            <CopyButton
                                value={member.mesh.ip}
                                label={`${member.name}’s private address`}
                                size="xs"
                            />
                        </span>
                    ) : (
                        'No private address yet'
                    )}
                    {member.isControlPlane && <span>Dashboard’s server</span>}
                </span>
            </span>
            <span className="flex flex-col items-end gap-0.5">
                {member.online ? (
                    <MeshStatus mesh={member.mesh} showPath={path === null} />
                ) : (
                    // An offline server isn't "Connected", whatever it last said (U37).
                    <Status state="failed" label="Offline" />
                )}
                {member.online && path && (
                    <span className="type-small text-muted-foreground tabular-nums">
                        {path}
                    </span>
                )}
            </span>
        </div>
    );
}

/**
 * The private network's one status word, never greener than its worst
 * member (U37): the coordinator failing, then servers that are offline or
 * not connected, then On.
 */
export function meshHeadline(
    mesh: App.Data.Servers.MeshOverviewData,
    members: Member[],
): { state: StatusState; label: string; detail?: string } {
    if (!(mesh.enabled && mesh.mode !== null)) {
        return { state: 'idle', label: 'Off' };
    }

    if (mesh.error !== null) {
        return { state: 'failed', label: 'Not working' };
    }

    const behind = members.filter(
        (member) => !member.online || member.mesh.state !== 'connected',
    ).length;

    return behind > 0
        ? {
              state: 'warning',
              label: `${members.length - behind} of ${members.length} connected`,
          }
        : { state: 'active', label: 'On', detail: meshModeLabels[mesh.mode] };
}

/** Problems first: offline, then not connected, then by name. */
function memberRank(member: Member): number {
    return !member.online ? 0 : member.mesh.state !== 'connected' ? 1 : 2;
}

function PrivateNetwork({
    mesh,
    losesStorage = [],
    members,
    meshLinks = [],
    recommendedPolicy,
    tags,
    errors,
}: Omit<Props, 'ingress' | 'appsDomain'>) {
    const [mode, setMode] = useState<Mode>(
        mesh.mode ?? (mesh.builtInAvailable ? 'embedded' : 'byo'),
    );
    const [rulesOpen, setRulesOpen] = useState(false);
    const on = mesh.enabled && mesh.mode !== null;
    const headline = meshHeadline(mesh, members);
    // The connection method is a choice few need: behind Advanced while the
    // built-in network does the job (U37).
    const [advanced, setAdvanced] = useState(
        mesh.mode === 'byo' || !mesh.builtInAvailable,
    );
    const sorted = [...members].sort(
        (a, b) => memberRank(a) - memberRank(b) || a.name.localeCompare(b.name),
    );

    return (
        <Section
            id="private-network"
            title="Private network"
            description="Encrypted connections between your servers, including servers at home behind a router."
            actions={
                <StatusPill
                    state={headline.state}
                    label={headline.label}
                    detail={headline.detail}
                />
            }
        >
            {mesh.error !== null && (
                <Callout tone="error" title={meshProblem.title}>
                    <p>
                        {meshProblem.detail}
                        {mesh.errorAt !== null &&
                            ` Last checked ${shortAge(mesh.errorAt)}.`}
                    </p>
                    <ErrorDetails text={mesh.error} />
                </Callout>
            )}
            <InputError message={errors?.mesh} />

            {on && sorted.length > 0 && (
                <SettingsCard title="Connected servers">
                    {sorted.map((member) => (
                        <NetworkMember
                            key={member.id}
                            member={member}
                            link={linkToDashboard(member, members, meshLinks)}
                        />
                    ))}
                </SettingsCard>
            )}

            <button
                type="button"
                aria-expanded={advanced}
                onClick={() => setAdvanced((value) => !value)}
                className="inline-flex w-fit items-center gap-1 rounded-md type-label text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
            >
                <ChevronRight
                    aria-hidden="true"
                    className={`size-3.5 transition-transform duration-fast ${advanced ? 'rotate-90' : ''}`}
                />
                Advanced: how servers connect
            </button>

            {advanced && (
                <OptionCards<Mode>
                    label="How servers connect"
                    value={mode}
                    onChange={setMode}
                    options={[
                        {
                            value: 'embedded',
                            title: 'Built-in',
                            description: mesh.builtInAvailable
                                ? 'Runs on the dashboard’s server and turns on when a second server joins.'
                                : 'Not available on this install.',
                            disabled: !mesh.builtInAvailable,
                        },
                        {
                            value: 'byo',
                            title: 'Your own Tailscale',
                            description:
                                'For teams that already run Tailscale (or Headscale) and want launchroom’s servers in it.',
                        },
                    ]}
                />
            )}

            {advanced &&
                mode === 'embedded' &&
                mesh.builtInAvailable &&
                !(mesh.enabled && mesh.mode === 'embedded') && (
                    <SettingsCard>
                        <SettingsRow
                            label={
                                mesh.enabled && mesh.mode === 'embedded'
                                    ? 'The built-in network is on'
                                    : 'Turn on the built-in network'
                            }
                            description={
                                mesh.enabled && mesh.mode === 'embedded'
                                    ? mesh.enabledAt
                                        ? `Since ${shortAge(mesh.enabledAt)}.`
                                        : undefined
                                    : 'Other servers must reach this dashboard over HTTPS. With UDP 3478 open, they can also connect directly.'
                            }
                        >
                            {!(mesh.enabled && mesh.mode === 'embedded') && (
                                <ConfirmAction
                                    trigger="Turn on now"
                                    title="Turn on the private network?"
                                    description={`Every server joins the built-in network. Servers using your own Tailscale network move over.${losesStorage.length > 0 ? ` ${listNames(losesStorage)} will stop answering, because its address belongs to a private network like Tailscale. Change it to an address in your local network first.` : ''}`}
                                    confirmLabel="Turn on"
                                    form={enable.form()}
                                />
                            )}
                        </SettingsRow>
                    </SettingsCard>
                )}

            {advanced && mode === 'byo' && (
                <SettingsCard
                    footer={
                        <span>
                            The auth key is stored encrypted and only reaches
                            servers an owner added or approved. Use one that
                            expires, limited to the tags{' '}
                            <span className="type-mono-small text-foreground">
                                {tags.join(', ')}
                            </span>
                            .
                        </span>
                    }
                >
                    <SettingsBody>
                        <Form
                            {...ownTailscale.form()}
                            resetOnSuccess={['authKey']}
                            options={{ preserveScroll: true }}
                            className="flex flex-col gap-5"
                        >
                            {({ processing, errors: formErrors }) => (
                                <>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="grid gap-1.5">
                                            <label
                                                htmlFor="loginServer"
                                                className="type-label"
                                            >
                                                Login server
                                            </label>
                                            <Input
                                                id="loginServer"
                                                name="loginServer"
                                                defaultValue={
                                                    mesh.loginServer ??
                                                    'https://controlplane.tailscale.com'
                                                }
                                                autoComplete="off"
                                                maxLength={512}
                                                className="type-mono"
                                            />
                                            <InputError
                                                message={formErrors.loginServer}
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <label
                                                htmlFor="authKey"
                                                className="type-label"
                                            >
                                                Auth key
                                            </label>
                                            <Input
                                                id="authKey"
                                                name="authKey"
                                                type="password"
                                                autoComplete="off"
                                                maxLength={1024}
                                            />
                                            <InputError
                                                message={formErrors.authKey}
                                            />
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <button
                                            type="button"
                                            aria-expanded={rulesOpen}
                                            onClick={() =>
                                                setRulesOpen((v) => !v)
                                            }
                                            className="inline-flex items-center gap-1 rounded-md type-small text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
                                        >
                                            <ChevronRight
                                                aria-hidden="true"
                                                className={`size-3.5 transition-transform duration-fast ${rulesOpen ? 'rotate-90' : ''}`}
                                            />
                                            Recommended access rules
                                        </button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            Use this network
                                        </Button>
                                    </div>
                                    {rulesOpen && (
                                        <pre className="max-h-72 overflow-auto rounded-lg bg-recessed p-3 type-mono-small">
                                            {recommendedPolicy}
                                        </pre>
                                    )}
                                </>
                            )}
                        </Form>
                    </SettingsBody>
                </SettingsCard>
            )}
        </Section>
    );
}

function PublicTraffic({
    ingress,
}: {
    ingress: App.Data.Ingress.IngressSettingsData;
}) {
    const { overview, edges } = ingress;

    return (
        <SettingsCard
            id="public-traffic"
            title="Public traffic"
            description="Requests for your apps enter through the servers that serve traffic. Your DNS records point at all of them."
            footer={
                overview.singlePointOfFailure && edges.length === 1 ? (
                    // A calm sentence, never a warning (D119, design-system §3.3).
                    <span>
                        All public traffic enters through {edges[0].name}. To
                        share it, turn on Serve traffic on a second server with
                        a public address. <LearnMore href={overview.guideUrl} />
                    </span>
                ) : undefined
            }
        >
            {edges.length === 0 ? (
                <SettingsRow
                    label="No server serves traffic yet"
                    description="Turn on Serve traffic on a server with a public address to put your apps online."
                />
            ) : (
                edges.map((edge) => {
                    const routes = edge.state
                        ? routeStates[edge.state]
                        : undefined;
                    const storage = edge.storage
                        ? storageStates[edge.storage]
                        : undefined;

                    return (
                        <SettingsRow
                            key={edge.id}
                            label={
                                <Link
                                    href={serverPage(edge.id)}
                                    className="hover:underline"
                                >
                                    {edge.name}
                                </Link>
                            }
                            description={
                                <>
                                    <span className="flex flex-wrap gap-x-3 gap-y-1">
                                        {edge.publicIpv4 && (
                                            <span className="type-mono-small">
                                                {edge.publicIpv4}
                                            </span>
                                        )}
                                        {routes ? (
                                            <Status
                                                state={routes.state}
                                                label={
                                                    edge.routes !== null
                                                        ? `${edge.routes} ${edge.routes === 1 ? 'address' : 'addresses'}`
                                                        : routes.label
                                                }
                                                className="type-small"
                                            />
                                        ) : (
                                            <span>Not reported yet</span>
                                        )}
                                        {storage && (
                                            <Status
                                                state={storage.state}
                                                label={storage.label}
                                                detail={
                                                    edge.mirrored !== null &&
                                                    edge.storage !== 'local'
                                                        ? `${edge.mirrored} mirrored`
                                                        : undefined
                                                }
                                                className="type-small"
                                            />
                                        )}
                                    </span>
                                    {edge.storage === 'degraded' && (
                                        <span className="block pt-1">
                                            {storageDegraded}
                                        </span>
                                    )}
                                    <ErrorDetails
                                        text={edge.message}
                                        className="pt-1"
                                    />
                                </>
                            }
                        >
                            {edge.controlPlane ? (
                                // The dashboard's server holds the shared copy; it
                                // says so only while sharing is set up, so the row
                                // never reads "Keeps its own" and "Shares" at once.
                                ingress.storageConfigured && (
                                    <span className="type-small text-muted-foreground">
                                        Holds the shared certificates
                                    </span>
                                )
                            ) : (
                                <label className="flex items-center gap-2 type-small text-muted-foreground">
                                    Share certificates
                                    <Switch
                                        checked={edge.shared}
                                        aria-label={`Share certificates with ${edge.name}`}
                                        onCheckedChange={(shared) =>
                                            router.put(
                                                updateEdge(edge.id).url,
                                                { shared },
                                                { preserveScroll: true },
                                            )
                                        }
                                    />
                                </label>
                            )}
                        </SettingsRow>
                    );
                })
            )}
        </SettingsCard>
    );
}

/**
 * One provider's credential fields. Secret fields are write-only: with
 * stored credentials of the same provider an empty field keeps its value.
 */
function DnsCredentialFields({
    option,
    keep,
    stored,
    errors,
}: {
    option: App.Data.Ingress.DnsProviderOptionData;
    keep: boolean;
    stored: Record<string, string | null>;
    errors: Record<string, string>;
}) {
    return (
        <div className="grid gap-4 sm:grid-cols-2">
            {option.fields.map((field) => {
                const id = `dns-${field.key}`;
                const name = `credentials[${field.key}]`;
                const error = errors[`credentials.${field.key}`];
                const current = keep
                    ? (stored[field.key] ?? undefined)
                    : undefined;

                return (
                    <div
                        key={`${option.value}-${field.key}`}
                        className={cn(
                            'grid content-start gap-1.5',
                            option.fields.length === 1 && 'sm:col-span-2',
                        )}
                    >
                        <label htmlFor={id} className="type-label">
                            {field.label}
                        </label>
                        {field.options !== null ? (
                            <select
                                id={id}
                                name={name}
                                defaultValue={
                                    current ?? Object.keys(field.options)[0]
                                }
                                className="h-9 rounded-md border bg-background px-3 type-body"
                            >
                                {Object.entries(field.options).map(
                                    ([value, label]) => (
                                        <option key={value} value={value}>
                                            {label}
                                        </option>
                                    ),
                                )}
                            </select>
                        ) : (
                            <Input
                                id={id}
                                name={name}
                                type={field.secret ? 'password' : 'text'}
                                autoComplete="off"
                                spellCheck={false}
                                maxLength={512}
                                defaultValue={
                                    field.secret ? undefined : current
                                }
                                pattern={field.pattern ?? undefined}
                                required={!keep}
                                placeholder={
                                    keep && field.secret
                                        ? 'Stored. Leave empty to keep it.'
                                        : undefined
                                }
                                className={cn(!field.secret && 'type-mono')}
                            />
                        )}
                        <InputError message={error} />
                    </div>
                );
            })}
        </div>
    );
}

function Certificates({
    ingress,
}: {
    ingress: App.Data.Ingress.IngressSettingsData;
}) {
    const docsUrl = useDocsUrl();
    const [provider, setProvider] = useState<App.Enums.DnsProvider | null>(
        ingress.dnsProvider ?? ingress.providers[0]?.value ?? null,
    );
    const option = ingress.providers.find((item) => item.value === provider);
    const keep = ingress.hasToken && provider === ingress.dnsProvider;
    const check =
        provider === ingress.dnsProvider ? ingress.verification : null;

    return (
        <SettingsCard
            id="certificates"
            title="Certificates"
            description="launchroom issues and renews an HTTPS certificate for every address."
        >
            <SettingsRow
                label="Wildcard certificates"
                description={
                    ingress.appsDomain === null
                        ? 'Needs your own domain first (App domains above).'
                        : ingress.wildcardActive
                          ? `One certificate covers every address under ${ingress.appsDomain}.`
                          : 'With a DNS provider, new addresses get HTTPS instantly, without rate limits.'
                }
            >
                {ingress.appsDomain === null ? (
                    <Button asChild size="sm" variant="outline">
                        <a href="#app-domains">Use your own domain</a>
                    </Button>
                ) : (
                    <StatusPill
                        state={ingress.wildcardActive ? 'active' : 'idle'}
                        label={ingress.wildcardActive ? 'On' : 'Per address'}
                    />
                )}
            </SettingsRow>

            {!ingress.modulesAvailable && (
                <SettingsRow
                    label={
                        <span className="inline-flex items-center gap-2">
                            <StatusIcon state="warning" />
                            Not available with the current web server image
                        </span>
                    }
                    description="Wildcard and shared certificates need launchroom’s web server image on the servers that serve traffic."
                />
            )}

            {ingress.appsDomain !== null && option !== undefined && (
                <SettingsBody>
                    <Form
                        {...update.form()}
                        key={provider}
                        resetOnSuccess
                        options={{ preserveScroll: true }}
                        className="flex flex-col gap-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="provider"
                                    value={option.value}
                                />
                                <div className="flex flex-col gap-2">
                                    <span className="type-label">
                                        DNS provider
                                    </span>
                                    <ChoiceTiles<App.Enums.DnsProvider>
                                        label="DNS provider"
                                        columns={3}
                                        value={provider}
                                        onChange={setProvider}
                                        options={ingress.providers.map(
                                            (item) => ({
                                                value: item.value,
                                                label: item.label,
                                                description:
                                                    item.value ===
                                                    ingress.dnsProvider
                                                        ? 'In use'
                                                        : undefined,
                                                media: (
                                                    <Logo
                                                        kind={item.value}
                                                        name={item.label}
                                                        size={32}
                                                        decorative
                                                    />
                                                ),
                                            }),
                                        )}
                                    />
                                    <InputError message={errors.provider} />
                                </div>
                                <div className="flex flex-col gap-3">
                                    <p className="type-small text-muted-foreground">
                                        {option.help} It’s stored encrypted and
                                        only sent to servers you share
                                        certificates with.
                                    </p>
                                    <DnsCredentialFields
                                        option={option}
                                        keep={keep}
                                        stored={ingress.storedFields}
                                        errors={errors}
                                    />
                                </div>
                                {check && (
                                    <Status
                                        state={check.ok ? 'active' : 'failed'}
                                        label={
                                            check.ok
                                                ? 'Credentials work'
                                                : 'Check failed'
                                        }
                                        detail={`${check.message} ${shortAge(check.checkedAt) ?? ''}`}
                                        className="type-small"
                                    />
                                )}
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Spinner />}
                                        Save and verify
                                    </Button>
                                    {ingress.dnsProvider !== null &&
                                        provider === ingress.dnsProvider && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                onClick={() =>
                                                    router.post(
                                                        verify().url,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                Verify again
                                            </Button>
                                        )}
                                </div>
                            </>
                        )}
                    </Form>
                </SettingsBody>
            )}

            <SettingsRow
                label="Shared certificate storage"
                description={
                    ingress.storageConfigured ? (
                        <>
                            Servers that serve traffic share certificates
                            through{' '}
                            <span className="type-mono-small text-foreground">
                                {ingress.storageAddress}
                            </span>{' '}
                            and keep a local copy.
                        </>
                    ) : (
                        <>
                            Each server that serves traffic keeps its own
                            certificates, which is fine with one.{' '}
                            <LearnMore
                                href={docsUrl(
                                    'servers/high-availability-ingress',
                                )}
                            />
                        </>
                    )
                }
            >
                <span className="type-small text-muted-foreground">
                    {ingress.storageConfigured ? 'On' : 'Off'}
                </span>
            </SettingsRow>

            {ingress.dnsProvider !== null && (
                <SettingsRow
                    label="Remove the DNS provider"
                    description="Deletes its credentials. Each address gets its own certificate again."
                >
                    <ConfirmAction
                        trigger="Remove"
                        title="Remove the DNS provider?"
                        description="Its credentials are deleted. Generated addresses get a certificate each again, issued on their first request."
                        confirmLabel="Remove"
                        form={destroy.form()}
                        destructive
                    />
                </SettingsRow>
            )}
        </SettingsCard>
    );
}

/**
 * Settings → Network (direction §9.1): how servers reach each other and
 * how the public reaches your apps, on one page. Instance owners only.
 */
export default function NetworkSettings({
    mesh,
    losesStorage = [],
    members,
    meshLinks = [],
    recommendedPolicy,
    tags,
    ingress,
    appsDomain,
    errors,
}: Props) {
    return (
        <>
            <Head title="Network" />
            <AppDomainsSettings
                key={appsDomain.domain ?? 'sslip'}
                setup={appsDomain}
            />
            <PrivateNetwork
                mesh={mesh}
                losesStorage={losesStorage}
                members={members}
                meshLinks={meshLinks}
                recommendedPolicy={recommendedPolicy}
                tags={tags}
                errors={errors}
            />
            <PublicTraffic ingress={ingress} />
            <Certificates ingress={ingress} />
        </>
    );
}

NetworkSettings.layout = SettingsLayout;
