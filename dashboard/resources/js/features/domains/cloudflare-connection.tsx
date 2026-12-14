import { router, useForm } from '@inertiajs/react';
import { ArrowUpRight, Globe } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Logo } from '@/components/logo';
import { ConfirmPopover } from '@/components/patterns/confirm-popover';
import { EmptyState } from '@/components/patterns/empty-state';
import PasswordInput from '@/components/password-input';
import {
    SettingsBody,
    SettingsCard,
    SettingsRow,
} from '@/components/settings/settings-card';
import { StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    destroy as disconnectRoute,
    update as connectRoute,
    verify as verifyRoute,
} from '@/routes/dns-settings';

type Page = App.Data.Dns.DnsSettingsPageData;
type Connection = App.Data.Dns.DnsConnectionData;

/** "example.com", "example.com and shop.dev", "example.com, shop.dev and 3 more". */
export function zoneList(zones: string[]): string {
    if (zones.length <= 2) {
        return zones.join(' and ');
    }

    return zones.length === 3
        ? `${zones[0]}, ${zones[1]} and ${zones[2]}`
        : `${zones[0]}, ${zones[1]} and ${zones.length - 2} more`;
}

/**
 * The steps to a DNS-only token (D156): the prefilled link, the zone
 * choice a template can't make, then the paste. The token is sent once
 * and never shown again.
 */
export function ConnectCloudflareForm({
    tokenUrl,
    certificateTokenAvailable,
    onDone,
}: {
    tokenUrl: string;
    certificateTokenAvailable: boolean;
    onDone?: () => void;
}) {
    const form = useForm<{ token: string; useCertificateToken: boolean }>({
        token: '',
        useCertificateToken: false,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, useCertificateToken: false }));
        form.put(connectRoute().url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onDone?.();
            },
        });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-5 px-5 py-4">
            <ol className="flex flex-col gap-4">
                <li className="flex gap-3">
                    <Step n={1} />
                    <span className="flex min-w-0 flex-col gap-2">
                        <span className="type-body font-medium">
                            Create a token in Cloudflare
                        </span>
                        <span className="type-small text-muted-foreground">
                            The link opens Cloudflare with Zone Read and DNS
                            Edit filled in. Changing DNS records is the only
                            thing the token can do.
                        </span>
                        <span>
                            <Button variant="outline" size="sm" asChild>
                                <a
                                    href={tokenUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Create token in Cloudflare
                                    <ArrowUpRight />
                                </a>
                            </Button>
                        </span>
                    </span>
                </li>
                <li className="flex gap-3">
                    <Step n={2} />
                    <span className="flex min-w-0 flex-col gap-0.5">
                        <span className="type-body font-medium">
                            Choose your zones
                        </span>
                        <span className="type-small text-muted-foreground">
                            Under Zone Resources, pick Include, Specific zone
                            and your domain. Add a row for each domain
                            launchroom should set up. Then Continue to summary
                            and Create Token.
                        </span>
                    </span>
                </li>
                <li className="flex gap-3">
                    <Step n={3} />
                    <span className="flex min-w-0 flex-1 flex-col gap-2">
                        <Label
                            htmlFor="cloudflare-token"
                            className="type-body font-medium"
                        >
                            Paste the token
                        </Label>
                        <span className="type-small text-muted-foreground">
                            Cloudflare shows it once. launchroom checks it,
                            keeps it encrypted and never shows it again.
                        </span>
                        <PasswordInput
                            id="cloudflare-token"
                            name="token"
                            autoComplete="off"
                            spellCheck={false}
                            value={form.data.token}
                            onChange={(event) =>
                                form.setData('token', event.target.value)
                            }
                        />
                        <InputError message={form.errors.token} />
                    </span>
                </li>
            </ol>
            <div className="flex flex-wrap items-center justify-end gap-2">
                {certificateTokenAvailable && (
                    <Button
                        type="button"
                        variant="ghost"
                        disabled={form.processing}
                        onClick={() => {
                            form.transform(() => ({
                                token: '',
                                useCertificateToken: true,
                            }));
                            form.put(connectRoute().url, {
                                preserveScroll: true,
                                onSuccess: () => onDone?.(),
                            });
                        }}
                    >
                        Use the certificate token instead
                    </Button>
                )}
                <Button
                    type="submit"
                    disabled={form.processing || form.data.token.trim() === ''}
                >
                    Connect
                </Button>
            </div>
        </form>
    );
}

function Step({ n }: { n: number }) {
    return (
        <span
            aria-hidden="true"
            className="flex size-6 shrink-0 items-center justify-center rounded-full border bg-recessed type-small font-medium tabular-nums"
        >
            {n}
        </span>
    );
}

/** The connected token: the zones it reaches, when it was checked, actions. */
function ConnectionRow({
    connection,
    canManage,
    onReplace,
}: {
    connection: Connection;
    canManage: boolean;
    onReplace: () => void;
}) {
    const [busy, setBusy] = useState(false);
    const failed = connection.lastError !== null;

    return (
        <SettingsRow
            align="start"
            media={<Logo kind="cloudflare" size={32} decorative />}
            label="Cloudflare"
            description={
                <span className="flex flex-col gap-1">
                    <span>
                        {connection.zones.length === 0
                            ? 'The token reaches no zone.'
                            : `Can change DNS for ${zoneList(connection.zones)}.`}
                    </span>
                    {failed ? (
                        <span className="flex items-start gap-1.5 text-foreground">
                            <StatusIcon state="failed" className="mt-0.5" />
                            <span>
                                <span className="sr-only">Error: </span>
                                {connection.lastError}
                            </span>
                        </span>
                    ) : (
                        connection.verifiedAt && (
                            <span className="flex items-center gap-1.5">
                                <StatusIcon state="active" />
                                Verified{' '}
                                <TimeAgo value={connection.verifiedAt} />
                            </span>
                        )
                    )}
                </span>
            }
        >
            {canManage && (
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={busy}
                        onClick={() =>
                            router.post(
                                verifyRoute().url,
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setBusy(true),
                                    onFinish: () => setBusy(false),
                                },
                            )
                        }
                    >
                        Verify again
                    </Button>
                    <Button variant="outline" size="sm" onClick={onReplace}>
                        Replace token
                    </Button>
                    <ConfirmPopover
                        tone="destructive"
                        title="Disconnect Cloudflare?"
                        consequence="Records launchroom set stay at Cloudflare. Delete the token in Cloudflare too, so it stops working there."
                        confirmLabel="Disconnect"
                        onConfirm={() =>
                            router.delete(disconnectRoute().url, {
                                preserveScroll: true,
                            })
                        }
                    >
                        <Button variant="ghost" size="sm">
                            Disconnect
                        </Button>
                    </ConfirmPopover>
                </div>
            )}
        </SettingsRow>
    );
}

/** Settings → DNS (D156): the team's Cloudflare connection for Set up DNS. */
export function DnsConnectionSettings({ page }: { page: Page }) {
    const { cloudflare, canManage } = page;
    const [replacing, setReplacing] = useState(false);

    return (
        <SettingsCard
            title="Cloudflare"
            description="With a connection, a domain whose DNS is at Cloudflare gets Set up DNS: launchroom shows the records it would add or change and writes them after you confirm. It only touches A, AAAA and CNAME records of your domains, never mail or other records."
            footer={
                cloudflare &&
                'The token stays in launchroom. Servers never receive it.'
            }
        >
            {cloudflare && (
                <ConnectionRow
                    connection={cloudflare}
                    canManage={canManage}
                    onReplace={() => setReplacing(true)}
                />
            )}
            {canManage && (!cloudflare || replacing) && (
                <ConnectCloudflareForm
                    tokenUrl={page.tokenUrl}
                    certificateTokenAvailable={page.certificateTokenAvailable}
                    onDone={() => setReplacing(false)}
                />
            )}
            {!canManage && !cloudflare && (
                <SettingsBody>
                    <EmptyState
                        icon={Globe}
                        title="Not connected"
                        variant="plain"
                    >
                        Owners and admins can connect Cloudflare, so launchroom
                        sets up DNS for your domains.
                    </EmptyState>
                </SettingsBody>
            )}
        </SettingsCard>
    );
}
