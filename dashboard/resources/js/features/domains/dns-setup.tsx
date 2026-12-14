import { ChevronRight, RefreshCw, Search } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import { LearnMore } from '@/components/patterns/learn-more';
import { StatusIcon } from '@/components/status';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { useNow } from '@/hooks/use-now';
import { cn } from '@/lib/utils';
import { CloudflareRecordHint } from './dns-check-result';
import type { DnsProviderHelp, DnsProviderKey } from './dns-providers';
import {
    commonProviders,
    dnsProviders,
    isDnsProvider,
    providerRecordName,
} from './dns-providers';
import { DnsRecordTable, recordFound } from './dns-record-table';
import { guessZone, lookupSentence, relativeName } from './domain-format';
import { SetUpDnsOffer } from './set-up-dns';
import { BACKGROUND_CHECK_MINUTES } from './use-dns-check';

type Domain = App.Data.Canvas.DomainData;
type DnsRecord = App.Data.Canvas.DnsRecordData;
type Check = App.Data.Domains.DnsCheckData;

/** The zone the last check found, or a guess from the name before it. */
export function domainZone(
    domain: Pick<Domain, 'hostname' | 'zone' | 'verification'>,
): string {
    return (
        domain.zone ?? domain.verification?.zone ?? guessZone(domain.hostname)
    );
}

/** A subdomain can point at the generated address with a CNAME (docs/05 §5). */
function cnameRecommended(domain: Domain): boolean {
    return domain.cnameTarget !== null && !domain.apex;
}

const storageKey = (id: string) => `launchroom:dns-provider:${id}`;

function stored(id: string): DnsProviderKey | null {
    try {
        const value = window.localStorage.getItem(storageKey(id));

        return isDnsProvider(value) ? value : null;
    } catch {
        return null;
    }
}

/**
 * Where this domain's DNS is managed: what the check detected from the
 * zone's NS records, else what the person picked (remembered per domain in
 * this browser), else unknown ("other" means they said it's none of ours).
 */
export function useDnsProvider(
    domain: Pick<Domain, 'id' | 'dnsProvider' | 'verification'>,
) {
    const found = domain.dnsProvider ?? domain.verification?.provider ?? null;
    const detected = isDnsProvider(found) ? found : null;
    const [picked, setPicked] = useState<DnsProviderKey | 'other' | null>(() =>
        stored(domain.id),
    );
    const key = detected ?? picked;

    return {
        key,
        detected: detected !== null,
        help: key && key !== 'other' ? dnsProviders[key] : null,
        pick: (value: DnsProviderKey | 'other' | null) => {
            setPicked(value);

            try {
                if (value === null || value === 'other') {
                    window.localStorage.removeItem(storageKey(domain.id));
                } else {
                    window.localStorage.setItem(storageKey(domain.id), value);
                }
            } catch {
                // Private windows: the choice lasts for this page only.
            }
        },
    };
}

type RecordRow = { type: string; name: string; value: string };

/**
 * One record table: names relative to the zone the way a registrar's form
 * asks for them (`www`, `@` or empty), what the last check saw per record,
 * and the full name as a hint while the provider is unknown.
 */
function RecordList({
    records,
    check,
    zone,
    provider,
}: {
    records: RecordRow[];
    check: Check | null;
    zone: string;
    provider: DnsProviderHelp | null;
}) {
    return (
        <DnsRecordTable
            records={records.map((record) => {
                const relative = relativeName(record.name, zone);

                return {
                    ...record,
                    name: providerRecordName(relative, provider),
                    found: recordFound(record, check),
                    nameHint: provider
                        ? undefined
                        : relative === '@'
                          ? `@ means ${record.name} itself`
                          : relative !== record.name
                            ? `or ${record.name}, depending on your provider`
                            : undefined,
                };
            })}
        />
    );
}

/**
 * The records to create, each value copyable. A subdomain gets a CNAME to
 * the service's generated address first when there is one: it keeps
 * pointing at the right servers when they change. A zone apex keeps the A
 * records (most DNS hosts allow no CNAME there) and mentions ALIAS/ANAME.
 */
export function DnsRecords({
    domain,
    provider = null,
}: {
    domain: Domain;
    provider?: DnsProviderHelp | null;
}) {
    const zone = domainZone(domain);
    const withWww = (records: DnsRecord[]): RecordRow[] =>
        domain.wwwRedirect
            ? [
                  ...records,
                  ...records.map((record) => ({
                      ...record,
                      name: `www.${record.name}`,
                  })),
              ]
            : records;
    const addresses = withWww(domain.dnsRecords);
    const target = domain.cnameTarget;
    const list = (records: RecordRow[]) => (
        <RecordList
            records={records}
            check={domain.verification}
            zone={zone}
            provider={provider}
        />
    );
    const noAddresses = (
        <p className="type-small text-muted-foreground">
            None of your servers that serve traffic has a public address yet.
            The records appear here once one has.
        </p>
    );

    if (target && cnameRecommended(domain)) {
        return (
            <div className="flex flex-col gap-4">
                <div className="flex flex-col gap-2">
                    <span className="flex items-center gap-2">
                        <span className="type-label">CNAME record</span>
                        <span className="inline-flex h-5 items-center rounded-full bg-hover px-2 type-small text-muted-foreground">
                            Recommended
                        </span>
                    </span>
                    {list(
                        withWww([
                            {
                                type: 'CNAME',
                                name: domain.hostname,
                                value: target,
                            },
                        ]),
                    )}
                    <p className="type-small text-muted-foreground">
                        It keeps pointing at the right servers when you add or
                        replace one.
                    </p>
                </div>
                <div className="flex flex-col gap-2">
                    <span className="type-label">
                        Or A records to your servers’ addresses
                    </span>
                    {addresses.length === 0 ? noAddresses : list(addresses)}
                </div>
                {!provider && <CloudflareRecordHint wildcard={false} />}
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-3">
            {addresses.length === 0 ? noAddresses : list(addresses)}
            {target && domain.apex && (
                <div className="flex flex-col gap-1 rounded-lg border bg-card px-4 py-3">
                    <p className="type-small text-muted-foreground">
                        If your DNS provider offers ALIAS, ANAME or CNAME
                        flattening for the domain itself, point it at this name
                        instead. It keeps pointing at the right servers when
                        they change.
                    </p>
                    <span className="flex min-w-0 items-center">
                        <code className="type-mono-small break-all">
                            {target}
                        </code>
                        <CopyButton
                            value={target}
                            label={`${target} alias target`}
                        />
                    </span>
                </div>
            )}
            {!provider && <CloudflareRecordHint wildcard={false} />}
        </div>
    );
}

/**
 * Provider-specific steps once launchroom knows where the DNS is managed:
 * the clicks to the record form, the one thing that trips people up there,
 * and the provider's own guide.
 */
export function ProviderHelp({
    help,
    detected,
    onChange,
}: {
    help: DnsProviderHelp;
    detected: boolean;
    onChange?: () => void;
}) {
    return (
        <div className="flex flex-col gap-2 rounded-lg border bg-card px-4 py-3">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                <span className="type-body font-medium">
                    In {help.name}
                    {detected && (
                        <span className="ml-2 type-small font-normal text-muted-foreground">
                            Found from your domain’s name servers
                        </span>
                    )}
                </span>
                {onChange && (
                    <Button variant="ghost" size="sm" onClick={onChange}>
                        Another provider
                    </Button>
                )}
            </div>
            <ol
                aria-label={`Where to add the records in ${help.name}`}
                className="flex flex-wrap items-center gap-1 type-small"
            >
                {help.path.map((step, index) => (
                    <li key={step} className="flex items-center gap-1">
                        {index > 0 && (
                            <ChevronRight
                                aria-hidden="true"
                                className="size-3.5 text-faint"
                            />
                        )}
                        <span className="rounded-md bg-hover px-1.5 py-0.5 text-foreground">
                            {step}
                        </span>
                    </li>
                ))}
            </ol>
            {help.note && (
                <p className="type-small text-muted-foreground">{help.note}</p>
            )}
            <p className="type-small text-muted-foreground">
                {help.apexName === 'empty'
                    ? `${help.name} wants the Name field empty for the domain itself.`
                    : `${help.name} uses @ in the Name field for the domain itself.`}{' '}
                <LearnMore href={help.help}>{help.name}’s guide</LearnMore>
            </p>
        </div>
    );
}

/** "Where do you manage DNS?": chips for the common providers. */
export function ProviderPicker({
    onPick,
}: {
    onPick: (value: DnsProviderKey | 'other') => void;
}) {
    return (
        <div className="flex flex-col gap-2 rounded-lg border bg-card px-4 py-3">
            <span className="type-body font-medium">
                Where do you manage DNS?
            </span>
            <span className="type-small text-muted-foreground">
                Usually where you bought the domain. Pick it for steps that
                match its screens.
            </span>
            <div className="flex flex-wrap gap-1.5 pt-1">
                {commonProviders.map((key) => (
                    <Button
                        key={key}
                        variant="outline"
                        size="sm"
                        onClick={() => onPick(key)}
                    >
                        {dnsProviders[key].name}
                    </Button>
                ))}
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => onPick('other')}
                >
                    Somewhere else
                </Button>
            </div>
        </div>
    );
}

/**
 * What the last check found, as a sentence, when it isn't right yet: "We
 * looked up example.com and found A 1.2.3.4. It should point to 5.6.7.8."
 */
export function LookupResult({ check }: { check: Check | null }) {
    if (
        !check ||
        check.status === 'ok' ||
        check.status === 'proxied' ||
        check.status === 'unknown'
    ) {
        return null;
    }

    const sentence = lookupSentence(check);

    if (sentence === null) {
        return null;
    }

    return (
        <div
            className={cn(
                'flex items-start gap-2.5 rounded-lg border bg-card px-4 py-3 type-small',
                check.status === 'mismatch' && 'border-status-error/30',
            )}
        >
            <Search
                aria-hidden="true"
                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
            />
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="[overflow-wrap:anywhere] text-foreground">
                    {sentence}
                </span>
                {check.status === 'mismatch' && (
                    <span className="text-muted-foreground">
                        Change the record at your DNS provider, or remove the
                        old one if there are two.
                    </span>
                )}
            </span>
        </div>
    );
}

/** "Next check in 8 s", ticking. */
function Countdown({ at }: { at: number }) {
    const now = useNow(true, 1000);
    const seconds = Math.max(0, Math.ceil((at - now) / 1000));

    return (
        <span className="tabular-nums">
            {seconds === 0
                ? 'Checking again now'
                : `Next check in ${seconds} s`}
        </span>
    );
}

/** "Next check in about 4 minutes": the background check, by the minute. */
function BackgroundCheck({ at }: { at: string | null }) {
    const now = useNow(at !== null, 30_000);
    const minutes =
        at === null
            ? null
            : Math.max(0, Math.round((new Date(at).getTime() - now) / 60_000));

    if (minutes === null) {
        return (
            <span>
                launchroom checks again every {BACKGROUND_CHECK_MINUTES}{' '}
                minutes.
            </span>
        );
    }

    return (
        <span className="tabular-nums">
            {minutes <= 1
                ? 'Next check within a minute.'
                : `Next check in about ${minutes} minutes.`}
        </span>
    );
}

/**
 * When the DNS check last answered, ticking ("Checked 12 seconds ago"),
 * and when it checks again: every 20 s while the setup is on screen, then
 * in the background every few minutes.
 */
export function CheckFreshness({
    checkedAt,
    checking,
    live,
    nextAt = null,
    backgroundAt = null,
}: {
    checkedAt: string | null;
    checking: boolean;
    live: boolean;
    nextAt?: number | null;
    /** The background check's next run (DnsCheckData.nextCheckAt). */
    backgroundAt?: string | null;
}) {
    if (!checking && checkedAt === null && !live) {
        return null;
    }

    return (
        <p
            className="flex flex-wrap items-center gap-x-2 gap-y-1 type-small text-muted-foreground"
            aria-live="polite"
        >
            {(checking || live) && <StatusIcon state="progress" />}
            {checking ? (
                'Checking DNS now'
            ) : (
                <>
                    {checkedAt !== null && (
                        <span>
                            Checked <TimeAgo value={checkedAt} />.
                        </span>
                    )}
                    {live && nextAt !== null ? (
                        <Countdown at={nextAt} />
                    ) : (
                        !live && <BackgroundCheck at={backgroundAt} />
                    )}
                </>
            )}
        </p>
    );
}

/**
 * The whole "point your DNS here" block (U44): what to expect, the
 * provider's steps (or a picker), the records, what the check found and
 * when it checks again. Used by the domain card and the add dialog.
 */
export function DnsSetup({
    domain,
    check,
    canCheck,
    heading,
}: {
    domain: Domain;
    check: {
        checking: boolean;
        live: boolean;
        nextAt: number | null;
        check: () => void;
    };
    canCheck: boolean;
    heading?: ReactNode;
}) {
    const provider = useDnsProvider(domain);
    const [changing, setChanging] = useState(false);

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <span className="type-body font-medium">
                        {heading ?? 'Point your DNS here'}
                    </span>
                    <span className="type-small text-muted-foreground">
                        DNS changes usually show up within a few minutes and can
                        take up to a day. launchroom keeps checking and the
                        domain goes live by itself.
                    </span>
                </div>
                {canCheck && (
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={check.checking}
                        onClick={check.check}
                    >
                        <RefreshCw
                            className={cn(
                                check.checking && 'motion-safe:animate-spin',
                            )}
                        />
                        Check now
                    </Button>
                )}
            </div>
            <SetUpDnsOffer
                domainId={domain.id}
                hostname={domain.hostname}
                zone={domainZone(domain)}
                offer={domain.dnsSetup}
            />
            {provider.help && !changing ? (
                <ProviderHelp
                    help={provider.help}
                    detected={provider.detected}
                    onChange={
                        provider.detected ? undefined : () => setChanging(true)
                    }
                />
            ) : (
                provider.key !== 'other' && (
                    <ProviderPicker
                        onPick={(value) => {
                            provider.pick(value);
                            setChanging(false);
                        }}
                    />
                )
            )}
            <DnsRecords domain={domain} provider={provider.help} />
            <LookupResult check={domain.verification} />
            <CheckFreshness
                checkedAt={domain.verification?.checkedAt ?? null}
                checking={check.checking}
                live={check.live}
                nextAt={check.nextAt}
                backgroundAt={domain.verification?.nextCheckAt ?? null}
            />
        </div>
    );
}
