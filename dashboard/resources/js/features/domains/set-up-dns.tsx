import { Link, router } from '@inertiajs/react';
import { ArrowRight, Cloud, Minus, Plus, RefreshCw, Wand2 } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { requestJson, RequestFailed } from '@/lib/http';
import { cn } from '@/lib/utils';
import { edit as dnsSettings } from '@/routes/dns-settings';
import { apply as applyRoute, plan as planRoute } from '@/routes/dns-setup';
import { relativeName } from './domain-format';

type Plan = App.Data.Dns.DnsSetupPlanData;
type Host = App.Data.Dns.DnsHostPlanData;
type Change = App.Data.Dns.DnsRecordChangeData;
type Offer = App.Enums.Dns.DnsSetupOffer;

/** "Set up DNS" or "Set up DNS for 4 domains". */
export function setUpDnsLabel(count: number): string {
    return count > 1 ? `Set up DNS for ${count} domains` : 'Set up DNS';
}

/** One diff line in words: what happens to the record. */
function changeVerb(change: Change): string {
    switch (change.change) {
        case 'add':
            return 'Add';
        case 'replace':
            return 'Replace';
        case 'remove':
            return 'Remove';
        case 'proxy':
            return change.proxied ? 'Proxy' : 'Stop proxying';
        default:
            return 'Keep';
    }
}

function ChangeIcon({ change }: { change: Change['change'] }) {
    const Icon =
        change === 'add'
            ? Plus
            : change === 'remove'
              ? Minus
              : change === 'keep'
                ? null
                : RefreshCw;

    return (
        <span
            aria-hidden="true"
            className={cn(
                'mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-md border bg-recessed text-muted-foreground',
                change === 'keep' && 'border-transparent bg-transparent',
            )}
        >
            {Icon ? (
                <Icon className="size-3" strokeWidth={2.5} />
            ) : (
                <StatusIcon state="active" />
            )}
        </span>
    );
}

function Value({ value }: { value: string }) {
    return (
        <code className="type-mono-small [overflow-wrap:anywhere] text-foreground">
            {value}
        </code>
    );
}

/**
 * One record change: "Replace A @ 203.0.113.9 → 198.51.100.4", the name
 * relative to the zone the way Cloudflare's DNS page lists it.
 */
function ChangeRow({ change, zone }: { change: Change; zone: string }) {
    const name = relativeName(change.name, zone);
    const struck = change.change === 'remove' || change.change === 'replace';

    return (
        <li
            className={cn(
                'flex items-start gap-2.5 py-2 type-small',
                change.change === 'keep' && 'text-muted-foreground',
            )}
        >
            <ChangeIcon change={change.change} />
            <span className="flex min-w-0 flex-1 flex-wrap items-center gap-x-1.5 gap-y-0.5">
                <span className="font-medium text-foreground">
                    {changeVerb(change)}
                </span>
                <span className="type-mono-small">{change.type}</span>
                <span className="type-mono-small">{name}</span>
                {change.from !== null && change.change !== 'keep' && (
                    <span className={cn(struck && 'line-through')}>
                        <Value value={change.from} />
                    </span>
                )}
                {change.to !== null &&
                    (change.change === 'replace' ||
                        change.change === 'add' ||
                        change.change === 'keep' ||
                        change.change === 'proxy') && (
                        <>
                            {change.change === 'replace' && (
                                <ArrowRight
                                    aria-label="becomes"
                                    className="size-3.5 text-muted-foreground"
                                />
                            )}
                            {change.change !== 'proxy' && (
                                <Value value={change.to} />
                            )}
                        </>
                    )}
                {change.proxied && change.change !== 'remove' && (
                    <span className="inline-flex items-center gap-1 text-muted-foreground">
                        <Cloud aria-hidden="true" className="size-3.5" />
                        Proxied
                    </span>
                )}
            </span>
        </li>
    );
}

/** The diff of one name: its changes, what stays, or why nothing changes. */
function HostPlan({ host }: { host: Host }) {
    const zone = host.zone ?? host.hostname;

    return (
        <li className="flex flex-col gap-1 py-3 first:pt-0 last:pb-0">
            <span className="type-body font-medium [overflow-wrap:anywhere]">
                {host.hostname}
            </span>
            {host.refusal !== null ? (
                <p className="flex items-start gap-2 type-small text-muted-foreground">
                    <StatusIcon state="warning" className="mt-0.5" />
                    <span>
                        <span className="sr-only">Not changed: </span>
                        {host.refusal}
                    </span>
                </p>
            ) : (
                <>
                    <ul className="flex flex-col">
                        {host.changes.map((change, index) => (
                            <ChangeRow
                                key={`${change.change}-${change.type}-${index}`}
                                change={change}
                                zone={zone}
                            />
                        ))}
                    </ul>
                    {host.note !== null && (
                        <p className="type-small text-muted-foreground">
                            {host.note}
                        </p>
                    )}
                </>
            )}
            {host.untouched.length > 0 && (
                <p className="type-small text-muted-foreground">
                    Stays as it is:{' '}
                    {host.untouched.map((record, index) => (
                        <span key={record}>
                            {index > 0 && ', '}
                            <code className="type-mono-small [overflow-wrap:anywhere]">
                                {record}
                            </code>
                        </span>
                    ))}
                </p>
            )}
        </li>
    );
}

/** The dialog's body once the plan is in: the toggle, the diff, the confirm. */
export function DnsPlanView({
    plan,
    proxied,
    onProxiedChange,
    busy,
    onApply,
    onCancel,
}: {
    plan: Plan;
    proxied: boolean;
    onProxiedChange: (value: boolean) => void;
    busy: boolean;
    onApply: () => void;
    onCancel: () => void;
}) {
    const count = plan.changeCount;
    const refused = plan.hosts.filter((host) => host.refusal !== null).length;

    return (
        <div className="flex flex-col gap-5">
            <label className="flex items-start justify-between gap-4 rounded-lg border bg-card px-4 py-3">
                <span className="flex flex-col gap-0.5">
                    <span className="type-body font-medium">
                        Through Cloudflare
                    </span>
                    <span className="type-small text-muted-foreground">
                        Visitors go through Cloudflare’s proxy (the orange
                        cloud). Leave it off unless you use Cloudflare’s cache
                        or protection; launchroom handles HTTPS either way.
                    </span>
                </span>
                <Switch
                    checked={proxied}
                    disabled={busy}
                    onCheckedChange={onProxiedChange}
                    aria-label="Through Cloudflare"
                />
            </label>
            <ul className="flex flex-col divide-y">
                {plan.hosts.map((host) => (
                    <HostPlan key={host.hostname} host={host} />
                ))}
            </ul>
            <p className="type-small text-muted-foreground">
                launchroom only changes A, AAAA and CNAME records of these
                names. Mail and other records stay as they are.
            </p>
            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-between">
                <span className="type-small text-muted-foreground">
                    {count === 0
                        ? refused > 0
                            ? 'Nothing launchroom may change here.'
                            : 'The records are already right.'
                        : refused > 0
                          ? `${refused === 1 ? 'One name stays' : `${refused} names stay`} as it is.`
                          : null}
                </span>
                <div className="flex gap-2 sm:justify-end">
                    <Button variant="outline" onClick={onCancel}>
                        {count === 0 ? 'Close' : 'Cancel'}
                    </Button>
                    {count > 0 && (
                        <Button disabled={busy} onClick={onApply}>
                            {count === 1
                                ? 'Apply 1 change'
                                : `Apply ${count} changes`}
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}

/**
 * Set up DNS (D156): reads what Cloudflare holds for the domains, shows
 * exactly what launchroom would add, replace or remove, and writes it after
 * one confirm. Changing the Cloudflare toggle reads the plan again.
 */
export function SetUpDnsDialog({
    domainIds,
    open,
    onOpenChange,
    title,
}: {
    domainIds: string[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
}) {
    const [plan, setPlan] = useState<Plan | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [proxied, setProxied] = useState<boolean | null>(null);
    const [busy, setBusy] = useState(false);
    const key = domainIds.join(',');

    const load = useCallback(
        (value: boolean | null) => {
            setBusy(true);
            setError(null);
            requestJson<Plan>('post', planRoute().url, {
                domains: key.split(','),
                proxied: value,
            })
                .then((next) => {
                    setPlan(next);
                    setProxied(next.proxied);
                })
                .catch((failed: unknown) =>
                    setError(
                        failed instanceof RequestFailed
                            ? failed.message
                            : 'Cloudflare could not be read. Try again in a moment.',
                    ),
                )
                .finally(() => setBusy(false));
        },
        [key],
    );

    useEffect(() => {
        if (open) {
            setPlan(null);
            load(null);
        }
    }, [open, load]);

    const apply = () => {
        if (!plan || proxied === null) {
            return;
        }

        setBusy(true);
        requestJson<Plan>('post', applyRoute().url, {
            domains: key.split(','),
            proxied,
            fingerprint: plan.fingerprint,
        })
            .then(() => {
                toast.success(
                    'Records changed at Cloudflare. launchroom checks DNS again in a few seconds.',
                );
                onOpenChange(false);
                router.reload();
            })
            .catch((failed: unknown) => {
                setError(
                    failed instanceof RequestFailed
                        ? failed.message
                        : 'The change failed. Try again in a moment.',
                );

                if (failed instanceof RequestFailed && failed.status === 409) {
                    load(proxied);
                }
            })
            .finally(() => setBusy(false));
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[85dvh] gap-5 overflow-y-auto sm:max-w-xl">
                <div className="flex flex-col gap-1.5">
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>
                        What launchroom changes at Cloudflare. Nothing happens
                        until you apply.
                    </DialogDescription>
                </div>
                {error !== null && (
                    <p
                        role="alert"
                        className="flex items-start gap-2 rounded-lg border border-status-error/30 bg-card px-4 py-3 type-small"
                    >
                        <StatusIcon state="failed" className="mt-0.5" />
                        <span>{error}</span>
                    </p>
                )}
                {plan === null ? (
                    error === null && (
                        <div
                            className="flex flex-col gap-3"
                            aria-busy="true"
                            aria-label="Reading the records at Cloudflare"
                        >
                            <Skeleton className="h-16 w-full" />
                            <Skeleton className="h-24 w-full" />
                        </div>
                    )
                ) : (
                    <DnsPlanView
                        plan={plan}
                        proxied={proxied ?? plan.proxied}
                        onProxiedChange={(value) => {
                            setProxied(value);
                            load(value);
                        }}
                        busy={busy}
                        onApply={apply}
                        onCancel={() => onOpenChange(false)}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * The Set up DNS line on a domain's DNS block: a button when the team's
 * Cloudflare token can edit the zone, else where to connect or extend it.
 */
export function SetUpDnsOffer({
    domainId,
    hostname,
    zone,
    offer,
}: {
    domainId: string;
    hostname: string;
    zone: string;
    offer: Offer | null;
}) {
    const [open, setOpen] = useState(false);

    if (offer === null) {
        return null;
    }

    if (offer !== 'ready') {
        return (
            <p className="flex flex-wrap items-center gap-x-2 gap-y-1 rounded-lg border bg-card px-4 py-3 type-small text-muted-foreground">
                <Wand2 aria-hidden="true" className="size-4 shrink-0" />
                <span className="min-w-0 flex-1">
                    {offer === 'connect'
                        ? `${zone} is at Cloudflare. launchroom can set the records for you once you connect it with a DNS-only token.`
                        : `Your Cloudflare token can’t change ${zone} yet. Add the zone to the token in Cloudflare, then verify it again.`}
                </span>
                <Button variant="outline" size="sm" asChild>
                    <Link href={dnsSettings().url}>
                        {offer === 'connect'
                            ? 'Connect Cloudflare'
                            : 'Open DNS settings'}
                    </Link>
                </Button>
            </p>
        );
    }

    return (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border bg-card px-4 py-3">
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-body font-medium">
                    Let launchroom set the records
                </span>
                <span className="type-small text-muted-foreground">
                    Through your Cloudflare connection, after you review the
                    changes.
                </span>
            </span>
            <Button size="sm" onClick={() => setOpen(true)}>
                <Wand2 />
                Set up DNS
            </Button>
            <SetUpDnsDialog
                domainIds={[domainId]}
                open={open}
                onOpenChange={setOpen}
                title={`Set up DNS for ${hostname}`}
            />
        </div>
    );
}

/** "Set up DNS for 4 domains": one plan and one confirm for several. */
export function SetUpDnsBulk({ domainIds }: { domainIds: string[] }) {
    const [open, setOpen] = useState(false);

    if (domainIds.length === 0) {
        return null;
    }

    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <Wand2 />
                {setUpDnsLabel(domainIds.length)}
            </Button>
            <SetUpDnsDialog
                domainIds={domainIds}
                open={open}
                onOpenChange={setOpen}
                title={setUpDnsLabel(domainIds.length)}
            />
        </>
    );
}

/** Skeleton-free preview for the design gallery: the dialog body as is. */
export function DnsPlanPreview({ plan }: { plan: Plan }) {
    const [proxied, setProxied] = useState(plan.proxied);

    return (
        <DnsPlanView
            plan={plan}
            proxied={proxied}
            onProxiedChange={setProxied}
            busy={false}
            onApply={() => undefined}
            onCancel={() => undefined}
        />
    );
}
