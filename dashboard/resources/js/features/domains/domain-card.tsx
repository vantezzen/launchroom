import { router } from '@inertiajs/react';
import {
    ArrowUpRight,
    Cloud,
    CornerDownRight,
    Globe,
    Lock,
    MoreHorizontal,
    RefreshCw,
    Trash2,
} from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { StatusPill } from '@/components/status';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Switch } from '@/components/ui/switch';
import domainRoutes from '@/routes/projects/domains';
import { retry } from '@/routes/projects/domains/certificate';
import { CertificateProblem } from './certificate-problem';
import { ProxyNote } from './dns-check-result';
import { DnsSetup } from './dns-setup';
import { middleTruncate } from './domain-format';
import type { Step } from './domain-steps';
import {
    DomainPath,
    certificateStep,
    dnsStep,
    edgeStep,
    overall,
} from './domain-steps';
import { useDnsCheck } from './use-dns-check';

type Domain = App.Data.Canvas.DomainData;
type Route = [project: string, environment: string, service: string];

/**
 * A long hostname cut in the middle (U44), the whole name on hover and in
 * the copy button.
 */
export function Hostname({
    value,
    max = 44,
    href,
    className,
}: {
    value: string;
    max?: number;
    href?: string;
    className?: string;
}) {
    const short = middleTruncate(value, max);
    const text = (
        <span title={short === value ? undefined : value}>{short}</span>
    );

    return (
        <span className="inline-flex min-w-0 items-center gap-1">
            {href ? (
                <a
                    href={href}
                    target="_blank"
                    rel="noreferrer"
                    className={
                        className ??
                        'inline-flex min-w-0 items-center gap-1 type-mono text-[15px] font-medium hover:underline'
                    }
                >
                    {text}
                    <ArrowUpRight
                        aria-hidden="true"
                        className="size-3.5 shrink-0 text-muted-foreground"
                    />
                    <span className="sr-only"> (opens in a new tab)</span>
                </a>
            ) : (
                <span className={className}>{text}</span>
            )}
            <CopyButton value={value} label={value} />
        </span>
    );
}

/**
 * A late renewal (U44): the certificate is still valid, launchroom retries
 * on its own every hour, Retry now asks the servers right away.
 */
function RenewalLate({
    route,
    canRetry,
}: {
    route: Parameters<typeof retry>[0];
    canRetry: boolean;
}) {
    const [busy, setBusy] = useState(false);

    return (
        <div className="flex flex-wrap items-start justify-between gap-3 border-t px-5 py-4">
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-body font-medium">
                    The certificate hasn’t renewed yet
                </span>
                <span className="type-small text-muted-foreground">
                    It still works until it expires. launchroom retries every
                    hour.
                </span>
            </div>
            {canRetry && (
                <Button
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    onClick={() => {
                        setBusy(true);
                        router.post(
                            retry(route).url,
                            {},
                            {
                                preserveScroll: true,
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    <RefreshCw
                        className={busy ? 'motion-safe:animate-spin' : ''}
                    />
                    Retry now
                </Button>
            )}
        </div>
    );
}

function ToggleRow({
    label,
    description,
    checked,
    disabled,
    aria,
    onChange,
    setting,
}: {
    label: ReactNode;
    description?: string;
    checked: boolean;
    disabled: boolean;
    aria: string;
    onChange: (value: boolean) => void;
    setting?: string;
}) {
    return (
        <div
            data-setting={setting}
            className="flex items-center justify-between gap-4 px-5 py-3"
        >
            <span className="flex min-w-0 flex-col">
                <span className="type-body [overflow-wrap:anywhere]">
                    {label}
                </span>
                {description && (
                    <span className="type-small text-muted-foreground">
                        {description}
                    </span>
                )}
            </span>
            <Switch
                checked={checked}
                disabled={disabled}
                aria-label={aria}
                onCheckedChange={onChange}
            />
        </div>
    );
}

/** A redirect domain's third step: where visitors go. */
function redirectStep(redirect: App.Data.Domains.DomainRedirectData): Step {
    return {
        state: 'active',
        title: redirect.status === 308 ? 'Redirects (308)' : 'Redirects (301)',
        detail: redirect.keepPath
            ? 'Keeps the path'
            : 'Every page to one address',
    };
}

/**
 * One domain (flows §9, U44): name and status, where a request goes (DNS,
 * HTTPS, the servers that serve it, or the redirect), the records to copy
 * with the provider's steps while DNS isn't there yet, then the www
 * redirect and HSTS switches and the routing editor (`children`).
 */
export function DomainCard({
    domain,
    route,
    edges,
    canUpdate,
    children,
}: {
    domain: Domain;
    route: Route;
    edges: App.Data.Canvas.EdgeServerData[];
    canUpdate: boolean;
    children?: ReactNode;
}) {
    const [busy, setBusy] = useState<'remove' | 'www' | 'hsts' | null>(null);
    const [removing, setRemoving] = useState(false);
    const opening = useRef(false);
    const custom = domain.kind === 'custom';
    const editable = custom && canUpdate;
    const redirect = domain.redirect;
    const params = {
        project: route[0],
        environment: route[1],
        service: route[2],
        domain: domain.id,
    };
    const dns = dnsStep(domain);
    const cert = certificateStep(domain, dns.state === 'active');
    const third = redirect ? redirectStep(redirect) : edgeStep({ edges });
    const status = overall(domain, dns, cert);
    const needsDns = custom && domain.verification?.status !== 'ok';
    const check = useDnsCheck(domain, route, editable && needsDns);
    const late =
        domain.certificate?.status === 'issued' &&
        domain.certificate.warning === 'expiring';
    const options = {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => setBusy(null),
    };

    return (
        <li
            id={domain.hostname}
            className="scroll-mt-20 overflow-hidden rounded-xl border bg-card shadow-card"
        >
            <div className="flex items-start gap-3 px-5 py-4">
                <span
                    aria-hidden="true"
                    className="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-lg border bg-recessed text-muted-foreground"
                >
                    {redirect ? (
                        <CornerDownRight className="size-4" />
                    ) : cert.state === 'active' ? (
                        <Lock className="size-4" />
                    ) : (
                        <Globe className="size-4" />
                    )}
                </span>
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <Hostname
                        value={domain.hostname}
                        href={`https://${domain.hostname}`}
                    />
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 type-small text-muted-foreground">
                        <StatusPill
                            state={status.state}
                            label={status.label}
                            className="@xl/settings:hidden"
                        />
                        {redirect ? (
                            <span className="inline-flex min-w-0 items-center gap-1">
                                Redirects to{' '}
                                <code className="type-mono-small [overflow-wrap:anywhere] text-foreground">
                                    {middleTruncate(redirect.url, 56)}
                                </code>
                            </span>
                        ) : (
                            <span>
                                {custom
                                    ? 'Your own domain'
                                    : 'Generated address'}
                            </span>
                        )}
                        {domain.throughCloudflare && (
                            <span className="inline-flex items-center gap-1">
                                <Cloud
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                                Through Cloudflare
                            </span>
                        )}
                        {domain.wwwRedirect && (
                            <span className="inline-flex items-center gap-1">
                                <CornerDownRight
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                                <code className="type-mono-small">
                                    www.{middleTruncate(domain.hostname, 32)}
                                </code>{' '}
                                redirects here
                            </span>
                        )}
                    </div>
                </div>
                <div className="flex shrink-0 items-center gap-1">
                    <StatusPill
                        state={status.state}
                        label={status.label}
                        className="hidden @xl/settings:inline-flex"
                    />
                    {editable && (
                        <ConfirmPopover
                            open={removing}
                            onOpenChange={setRemoving}
                            tone="destructive"
                            title={`Remove ${domain.hostname}?`}
                            consequence="Traffic to it stops right away and visitors get an error until you add it again. This doesn’t need a deploy."
                            confirmLabel="Remove domain"
                            onConfirm={() => {
                                setBusy('remove');
                                router.delete(
                                    domainRoutes.destroy(params).url,
                                    options,
                                );
                            }}
                        >
                            <span className="inline-flex">
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            variant="ghost"
                                            size="icon-sm"
                                            aria-label={`Options for ${domain.hostname}`}
                                        >
                                            <MoreHorizontal />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent
                                        align="end"
                                        // The confirm popover takes focus, not the trigger.
                                        onCloseAutoFocus={(event) => {
                                            if (opening.current) {
                                                opening.current = false;
                                                event.preventDefault();
                                            }
                                        }}
                                    >
                                        <DropdownMenuItem
                                            onSelect={() => check.check()}
                                        >
                                            <RefreshCw /> Check DNS now
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <a
                                                href={`https://${domain.hostname}`}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <ArrowUpRight /> Open
                                            </a>
                                        </DropdownMenuItem>
                                        {domain.canDelete && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem
                                                    variant="destructive"
                                                    disabled={busy !== null}
                                                    onSelect={() => {
                                                        opening.current = true;
                                                        setRemoving(true);
                                                    }}
                                                >
                                                    <Trash2 /> Remove domain…
                                                </DropdownMenuItem>
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </span>
                        </ConfirmPopover>
                    )}
                </div>
            </div>

            <DomainPath
                steps={[
                    { label: 'DNS', step: dns },
                    { label: 'HTTPS', step: cert },
                    { label: redirect ? 'Redirect' : 'Traffic', step: third },
                ]}
            />

            {domain.verification?.proxy && (
                <div className="border-t px-5 py-4">
                    <ProxyNote
                        proxy={domain.verification.proxy}
                        edges={edges}
                    />
                </div>
            )}

            {!needsDns && !late && (
                <CertificateProblem
                    certificate={domain.certificate}
                    route={params}
                    canRetry={canUpdate}
                />
            )}

            {!needsDns && late && (
                <RenewalLate route={params} canRetry={canUpdate} />
            )}

            {needsDns && (
                <div className="border-t bg-recessed px-5 py-4">
                    <DnsSetup
                        domain={domain}
                        check={check}
                        canCheck={editable}
                        heading={`Point ${middleTruncate(domain.hostname, 40)} here`}
                    />
                </div>
            )}

            {(domain.canRedirectWww || domain.canSetHsts) && (
                <div className="flex flex-col divide-y border-t">
                    {domain.canRedirectWww && (
                        <ToggleRow
                            setting="domain-www"
                            label={
                                <>
                                    Redirect{' '}
                                    <code className="type-mono-small">
                                        www.{domain.hostname}
                                    </code>{' '}
                                    here
                                </>
                            }
                            checked={domain.wwwRedirect}
                            disabled={!editable || busy !== null}
                            aria={`Redirect www.${domain.hostname} to ${domain.hostname}`}
                            onChange={(wwwRedirect) => {
                                setBusy('www');
                                router.patch(
                                    domainRoutes.update(params).url,
                                    { wwwRedirect },
                                    options,
                                );
                            }}
                        />
                    )}
                    {domain.canSetHsts && (
                        <ToggleRow
                            setting="domain-hsts"
                            label="Always HTTPS (HSTS)"
                            description="Browsers remember to use HTTPS once the certificate is issued."
                            checked={domain.hsts}
                            disabled={!editable || busy !== null}
                            aria={`HSTS for ${domain.hostname}`}
                            onChange={(hsts) => {
                                setBusy('hsts');
                                router.patch(
                                    domainRoutes.update(params).url,
                                    { hsts },
                                    options,
                                );
                            }}
                        />
                    )}
                </div>
            )}

            {children}
        </li>
    );
}
