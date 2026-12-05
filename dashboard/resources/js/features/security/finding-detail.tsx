import { Link, router } from '@inertiajs/react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    ChevronDown,
    ExternalLink,
    MoreHorizontal,
    RotateCw,
    ShieldCheck,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { CopyButton } from '@/components/copy-button';
import { MetaLine } from '@/components/patterns/meta-line';
import { SheetSection, SidePanel } from '@/components/patterns/sheet';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { plural } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import {
    data as findingData,
    dismiss as dismissRoute,
    investigate as investigateRoute,
    reopen as reopenRoute,
} from '@/routes/security/findings';
import { DismissReasonFields } from './dismiss-reason';
import { SeverityLine } from './finding-card';
import { ECOSYSTEM_LABEL, longDate, SCOPE_LABEL, versionText } from './format';
import { InvestigationReport } from './investigation-report';
import { securityKeys } from './query-keys';
import { byProject, riskFactors } from './shape';

type Detail = App.Data.Security.FindingDetailData;

export function useFindingDetail(id: string | null, initial?: Detail) {
    return useQuery({
        queryKey: securityKeys.finding(id),
        queryFn: ({ signal }) =>
            requestJson<Detail>(
                'get',
                findingData(id as string).url,
                undefined,
                signal,
            ),
        enabled: id !== null,
        initialData: initial,
        refetchInterval: (query) =>
            query.state.data?.investigation?.status === 'running'
                ? 3000
                : false,
    });
}

/** Plain text as paragraphs; https links only, never HTML (docs/22 §9.3). */
function PlainText({ text }: { text: string }) {
    return (
        <div className="flex flex-col gap-3 type-body [overflow-wrap:anywhere] text-muted-foreground">
            {text
                .split(/\n{2,}/)
                .slice(0, 40)
                .map((paragraph, index) => (
                    <p key={index}>
                        {paragraph
                            .split(/(https:\/\/[^\s<>"'`)]+)/g)
                            .map((part, i) =>
                                /^https:\/\/[^\s<>"'`)]+$/.test(part) ? (
                                    <a
                                        key={i}
                                        href={part}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-signal hover:underline"
                                    >
                                        {part}
                                    </a>
                                ) : (
                                    part
                                ),
                            )}
                    </p>
                ))}
        </div>
    );
}

function Fact({
    label,
    children,
    wide,
}: {
    label: string;
    children: ReactNode;
    wide?: boolean;
}) {
    return (
        <div
            className={cn(
                'flex min-w-0 flex-col gap-0.5',
                wide && 'sm:col-span-2',
            )}
        >
            <dt className="type-small text-muted-foreground">{label}</dt>
            <dd className="min-w-0 type-body [overflow-wrap:anywhere]">
                {children}
            </dd>
        </div>
    );
}

/**
 * A finding (docs/22 §9.3): the fix and the facts, why it is or isn't
 * urgent as a checklist, the investigation with its next steps, the
 * advisory.
 */
export function FindingDetailBody({
    detail,
    onChanged,
    menu,
    actionsInHeader = false,
}: {
    detail: Detail;
    onChanged: () => void;
    /** Shown at the end of the severity row (the sheet has no room in its header). */
    menu?: ReactNode;
    /** The page shows Investigate and Not affected in its header (`FindingActions`). */
    actionsInHeader?: boolean;
}) {
    const finding = detail.finding;
    const urgent = finding.level === 'action_needed';
    const [busy, setBusy] = useState(false);

    const investigate = async () => {
        setBusy(true);

        try {
            await requestJson('post', investigateRoute(finding.id).url);
            toast.success(`Checking ${finding.service.name}`);
            onChanged();
        } catch (error) {
            toast.error((error as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <SheetSection>
                <div className="flex min-h-8 items-center gap-3">
                    <SeverityLine
                        severity={finding.severity}
                        cvss={finding.cvss}
                        knownExploited={finding.knownExploited}
                        knownExploitedSince={finding.knownExploitedSince}
                        className="type-body"
                    />
                    {finding.status === 'dismissed' && (
                        <span className="type-body text-muted-foreground">
                            Marked not affected
                        </span>
                    )}
                    {menu && <div className="ml-auto">{menu}</div>}
                </div>
            </SheetSection>

            <HowToFix detail={detail} />

            <SheetSection>
                <dl className="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
                    <Fact label="Service">
                        <span className="flex flex-wrap items-baseline gap-x-2">
                            <Link
                                href={finding.service.href}
                                className="font-medium hover:underline"
                            >
                                {finding.service.name}
                            </Link>
                            <MetaLine className="type-small text-muted-foreground">
                                {finding.service.projectName}
                                {finding.service.environmentName}
                            </MetaLine>
                        </span>
                    </Fact>
                    <Fact label="Public on">
                        {detail.domains.length > 0 ? (
                            <span className="type-mono font-mono">
                                {detail.domains.join(', ')}
                            </span>
                        ) : (
                            <span className="text-muted-foreground">
                                No public domain
                            </span>
                        )}
                    </Fact>
                    <Fact label="Scope">
                        {SCOPE_LABEL[detail.scope] ?? detail.scope}
                        {detail.presence === 'bundled'
                            ? ', bundled'
                            : ', installed'}
                        {detail.direct ? ', direct dependency' : ''}
                        {detail.lockfile && (
                            <span className="text-muted-foreground">
                                {' '}
                                ({detail.lockfile})
                            </span>
                        )}
                    </Fact>
                    <Fact label="Ecosystem">
                        {ECOSYSTEM_LABEL[finding.ecosystem] ??
                            finding.ecosystem}
                    </Fact>
                    {detail.deployment && (
                        <Fact label="Found in">
                            <Link
                                href={detail.deployment.href}
                                className="hover:underline"
                            >
                                {detail.deployment.at ? (
                                    <>
                                        The deploy from{' '}
                                        <TimeAgo value={detail.deployment.at} />
                                    </>
                                ) : (
                                    'Its deployment'
                                )}
                            </Link>
                            {detail.deployment.sha && (
                                <span className="text-muted-foreground">
                                    {' '}
                                    (commit{' '}
                                    <span className="font-mono">
                                        {detail.deployment.sha}
                                    </span>
                                    )
                                </span>
                            )}
                        </Fact>
                    )}
                    {detail.otherServices.length > 0 && (
                        <Fact label="Also in" wide>
                            <AlsoIn services={detail.otherServices} />
                        </Fact>
                    )}
                </dl>
            </SheetSection>

            <SheetSection
                title={urgent ? 'Why it needs action' : 'Why it isn’t urgent'}
            >
                <RiskFactors checks={detail.checks} />
                {finding.status === 'dismissed' && detail.dismissedReason && (
                    <p className="mt-3 rounded-lg bg-recessed px-3 py-2 type-small text-muted-foreground">
                        Marked not affected
                        {detail.dismissedBy
                            ? ` by ${detail.dismissedBy}`
                            : ''}:{' '}
                        {detail.dismissedReason}.
                        {detail.dismissedNote ? ` ${detail.dismissedNote}` : ''}
                    </p>
                )}
            </SheetSection>

            <SheetSection
                title="Investigation"
                control={
                    !actionsInHeader &&
                    detail.canInvestigate &&
                    detail.investigation?.status !== 'running' ? (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={busy}
                            onClick={() => void investigate()}
                        >
                            {detail.investigation
                                ? 'Investigate again'
                                : 'Investigate'}
                        </Button>
                    ) : undefined
                }
            >
                {detail.investigation ? (
                    <InvestigationReport
                        investigation={detail.investigation}
                        firewallUrl={detail.firewallUrl}
                        canChangeFirewall={detail.canChangeFirewall}
                        onChanged={onChanged}
                    />
                ) : (
                    <p className="type-small text-muted-foreground">
                        An investigation reads the containers, the firewall’s
                        results and the requests of the last 7 days.
                    </p>
                )}
            </SheetSection>

            {detail.advisory && (
                <SheetSection title="Advisory">
                    <div className="flex flex-col gap-4">
                        <MetaLine className="type-small text-muted-foreground">
                            {detail.advisory.ids.slice(0, 4).map((id) => (
                                <code key={id} className="font-mono">
                                    {id}
                                </code>
                            ))}
                            {detail.advisory.published
                                ? `Published ${longDate(detail.advisory.published)}`
                                : null}
                        </MetaLine>
                        {detail.advisory.summary && (
                            <p className="type-body font-medium [overflow-wrap:anywhere]">
                                {detail.advisory.summary}
                            </p>
                        )}
                        {detail.advisory.details && (
                            <PlainText text={detail.advisory.details} />
                        )}
                        {(detail.advisory.cvssV3 || detail.advisory.cvssV4) && (
                            <details className="type-small text-muted-foreground">
                                <summary className="cursor-pointer hover:text-foreground">
                                    Score details
                                </summary>
                                <code className="mt-1.5 block type-mono-small break-all">
                                    {detail.advisory.cvssV3 ??
                                        detail.advisory.cvssV4}
                                </code>
                            </details>
                        )}
                        {detail.advisory.references.length > 0 && (
                            <ul className="flex flex-col gap-1.5 type-small">
                                {detail.advisory.references
                                    .slice(0, 8)
                                    .map((reference) => (
                                        <li key={reference.href}>
                                            <a
                                                href={reference.href}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-flex items-center gap-1 text-signal hover:underline"
                                            >
                                                {reference.label}
                                                <ExternalLink
                                                    aria-hidden="true"
                                                    className="size-3"
                                                />
                                            </a>
                                        </li>
                                    ))}
                            </ul>
                        )}
                        <p className="type-small text-faint">
                            {detail.advisory.source}
                        </p>
                    </div>
                </SheetSection>
            )}

            <FindingHistory detail={detail} />
        </>
    );
}

/**
 * "How to fix" (docs/22 §9.3, D125), the first thing under the severity:
 * the one step in a sentence (FindingFixData), its button (Redeploy for
 * an image service, the settings for a newer image, blocking at the
 * firewall while no fix exists) or the command, then installed → fixed.
 */
export function HowToFix({ detail }: { detail: Detail }) {
    const { fix, finding } = detail;
    const [busy, setBusy] = useState(false);
    const blockInstead =
        fix.kind === 'none' &&
        detail.domains.length > 0 &&
        detail.wafMode !== 'block' &&
        detail.canChangeFirewall;

    const redeploy = () => {
        if (!fix.redeployUrl) {
            return;
        }

        setBusy(true);
        router.post(fix.redeployUrl, {}, { onFinish: () => setBusy(false) });
    };

    return (
        <SheetSection title="How to fix">
            <div data-how-to-fix={fix.kind} className="flex flex-col gap-3">
                <p className="type-body">{fix.text}</p>
                {fix.command && (
                    <div className="flex min-w-0 items-center gap-2 rounded-md bg-recessed py-1.5 pr-1.5 pl-3">
                        <code className="min-w-0 flex-1 truncate type-mono-small">
                            {fix.command}
                        </code>
                        <CopyButton value={fix.command} label="command" />
                    </div>
                )}
                {(fix.redeployUrl || fix.settingsUrl || blockInstead) && (
                    <div className="flex flex-wrap items-center gap-2">
                        {fix.redeployUrl && (
                            <Button
                                size="sm"
                                disabled={busy}
                                onClick={redeploy}
                            >
                                <RotateCw aria-hidden="true" />
                                Redeploy {finding.service.name}
                            </Button>
                        )}
                        {fix.settingsUrl && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={fix.settingsUrl}>
                                    Open {finding.service.name}’s settings
                                </Link>
                            </Button>
                        )}
                        {blockInstead && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={detail.firewallUrl}>
                                    Block attacks on {finding.service.name}
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
                {fix.kind !== 'fixed' && (
                    <div className="grid grid-cols-2 overflow-hidden rounded-lg border sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
                        <div className="flex min-w-0 flex-col gap-0.5 px-4 py-3">
                            <span className="type-small text-muted-foreground">
                                Installed
                            </span>
                            <code className="truncate type-mono">
                                {finding.package}{' '}
                                <span className="text-muted-foreground">
                                    {versionText(finding.version)}
                                </span>
                            </code>
                        </div>
                        <div className="flex min-w-0 flex-col gap-0.5 border-l px-4 py-3">
                            <span className="type-small text-muted-foreground">
                                Fixed in
                            </span>
                            <code className="truncate type-mono">
                                {finding.fixedVersion ?? (
                                    <span className="font-sans text-muted-foreground">
                                        No fix yet
                                    </span>
                                )}
                            </code>
                        </div>
                        <div className="col-span-2 flex min-w-0 flex-col gap-0.5 border-t px-4 py-3 sm:col-span-1 sm:border-t-0 sm:border-l">
                            <span className="type-small text-muted-foreground">
                                First seen
                            </span>
                            <span className="type-body">
                                <TimeAgo value={finding.firstSeenAt} />
                            </span>
                        </div>
                    </div>
                )}
            </div>
        </SheetSection>
    );
}

/** The evaluated rules split into "Makes it riskier" and "Makes it safer". */
function RiskFactors({ checks }: { checks: Detail['checks'] }) {
    const { riskier, safer } = riskFactors(checks);
    const column = (
        title: string,
        items: Detail['checks'],
        Icon: typeof TriangleAlert,
    ) =>
        items.length > 0 && (
            <div className="flex min-w-0 flex-col gap-2">
                <h4 className="type-small text-muted-foreground">{title}</h4>
                <ul className="flex flex-col gap-2">
                    {items.map((check) => (
                        <li
                            key={check.rule}
                            className="flex items-start gap-2.5 type-body"
                        >
                            <Icon
                                aria-hidden="true"
                                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            />
                            <span>{check.label}</span>
                        </li>
                    ))}
                </ul>
            </div>
        );

    return (
        <div className="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
            {column('Makes it riskier', riskier, TriangleAlert)}
            {column('Makes it safer', safer, ShieldCheck)}
        </div>
    );
}

/** "Also in 40 services", grouped by project, collapsed until asked. */
export function AlsoIn({
    services,
    defaultOpen = false,
}: {
    services: App.Data.Security.SecurityServiceRefData[];
    defaultOpen?: boolean;
}) {
    const [open, setOpen] = useState(defaultOpen);
    const projects = byProject(services);

    return (
        <div className="flex flex-col gap-2">
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                className="inline-flex items-center gap-1.5 self-start rounded-md text-left hover:underline focus-visible:outline-2 focus-visible:outline-signal"
            >
                <ChevronDown
                    aria-hidden="true"
                    className={cn(
                        'size-4 shrink-0 text-muted-foreground transition-transform',
                        !open && '-rotate-90',
                    )}
                />
                {plural(services.length, 'more service')}
                {projects.length > 1 && (
                    <span className="text-muted-foreground">
                        in {plural(projects.length, 'project')}
                    </span>
                )}
            </button>
            {open && (
                <ul className="flex flex-col gap-2.5 border-l pl-3">
                    {projects.map((group) => (
                        <li key={group.project} className="flex flex-col gap-1">
                            <span className="type-small text-muted-foreground">
                                {group.project}
                            </span>
                            <ul className="flex flex-wrap gap-1.5">
                                {group.services.map((service) => (
                                    <li
                                        key={service.id + service.environmentId}
                                    >
                                        <Link
                                            href={service.href}
                                            className="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 type-small hover:bg-hover"
                                        >
                                            <span className="font-medium">
                                                {service.name}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {service.environmentName}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

type HistoryEvent = { key: string; at: string; text: string };

/** Found, investigated, marked not affected and fixed, oldest first. */
export function findingHistory(detail: Detail): HistoryEvent[] {
    const events: HistoryEvent[] = [
        {
            key: 'found',
            at: detail.finding.firstSeenAt,
            text: `Found in ${detail.finding.service.name}`,
        },
    ];

    if (detail.investigation) {
        events.push({
            key: 'investigated',
            at: detail.investigation.startedAt,
            text: detail.investigation.startedBy
                ? `Investigated by ${detail.investigation.startedBy}`
                : 'Investigated automatically',
        });
    }

    if (detail.dismissedAt) {
        events.push({
            key: 'dismissed',
            at: detail.dismissedAt,
            text: detail.dismissedBy
                ? `Marked not affected by ${detail.dismissedBy}`
                : 'Marked not affected',
        });
    }

    if (detail.resolvedAt) {
        events.push({
            key: 'fixed',
            at: detail.resolvedAt,
            text: 'Fixed: the live deployment no longer has this version',
        });
    }

    return events.sort((a, b) => Date.parse(a.at) - Date.parse(b.at));
}

function FindingHistory({ detail }: { detail: Detail }) {
    return (
        <SheetSection title="History">
            <ol className="flex flex-col gap-2.5 border-l pl-4">
                {findingHistory(detail).map((event) => (
                    <li
                        key={event.key}
                        className="flex flex-wrap items-baseline justify-between gap-x-4 type-body"
                    >
                        <span>{event.text}</span>
                        <span className="type-small text-muted-foreground">
                            {longDate(event.at)}
                        </span>
                    </li>
                ))}
            </ol>
        </SheetSection>
    );
}

/**
 * The finding page's header actions (docs/22 §9.3): Investigate (again)
 * first, then "Not affected…" or "Reopen".
 */
export function FindingActions({
    detail,
    onChanged,
}: {
    detail: Detail;
    onChanged: () => void;
}) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const finding = detail.finding;
    const running = detail.investigation?.status === 'running';

    const investigate = async () => {
        setBusy(true);

        try {
            await requestJson('post', investigateRoute(finding.id).url);
            toast.success(`Checking ${finding.service.name}`);
            onChanged();
        } catch (error) {
            toast.error((error as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const reopen = async () => {
        try {
            await requestJson('post', reopenRoute(finding.id).url);
            toast.success('Reopened');
            onChanged();
        } catch (error) {
            toast.error((error as Error).message);
        }
    };

    return (
        <>
            {detail.canInvestigate && finding.status !== 'resolved' && (
                <Button
                    size="sm"
                    // How to fix holds the page's primary action.
                    variant="outline"
                    disabled={busy || running}
                    onClick={() => void investigate()}
                >
                    {running
                        ? 'Investigating…'
                        : detail.investigation
                          ? 'Investigate again'
                          : 'Investigate'}
                </Button>
            )}
            {detail.canDismiss &&
                (finding.status === 'dismissed' ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => void reopen()}
                    >
                        Reopen
                    </Button>
                ) : finding.status === 'open' ? (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setOpen(true)}
                    >
                        Not affected…
                    </Button>
                ) : null)}
            <DismissDialog
                open={open}
                onOpenChange={setOpen}
                detail={detail}
                onDismissed={onChanged}
            />
        </>
    );
}

/** "Not affected…" and "Reopen" (docs/22 §5.5). */
export function FindingMenu({
    detail,
    onChanged,
}: {
    detail: Detail;
    onChanged: () => void;
}) {
    const [open, setOpen] = useState(false);

    if (!detail.canDismiss) {
        return null;
    }

    const reopen = async () => {
        try {
            await requestJson('post', reopenRoute(detail.finding.id).url);
            toast.success('Reopened');
            onChanged();
        } catch (error) {
            toast.error((error as Error).message);
        }
    };

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        size="icon-sm"
                        variant="ghost"
                        aria-label="More actions"
                    >
                        <MoreHorizontal aria-hidden="true" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {detail.finding.status === 'dismissed' ? (
                        <DropdownMenuItem onSelect={() => void reopen()}>
                            Reopen
                        </DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem onSelect={() => setOpen(true)}>
                            Not affected…
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
            <DismissDialog
                open={open}
                onOpenChange={setOpen}
                detail={detail}
                onDismissed={onChanged}
            />
        </>
    );
}

function DismissDialog({
    open,
    onOpenChange,
    detail,
    onDismissed,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    detail: Detail;
    onDismissed: () => void;
}) {
    const [reason, setReason] = useState<string>('not_used');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);

    const submit = async () => {
        setBusy(true);

        try {
            await requestJson('post', dismissRoute(detail.finding.id).url, {
                reason,
                note: note.trim() === '' ? null : note,
            });
            toast.success('Marked not affected');
            onOpenChange(false);
            onDismissed();
        } catch (error) {
            toast.error((error as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogTitle>Not affected</DialogTitle>
                <DialogDescription>
                    {detail.finding.service.name} stops showing{' '}
                    {detail.finding.advisory} until it gets more urgent.
                </DialogDescription>
                <DismissReasonFields
                    reason={reason}
                    onReasonChange={setReason}
                    note={note}
                    onNoteChange={setNote}
                />
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="ghost">Cancel</Button>
                    </DialogClose>
                    <Button disabled={busy} onClick={() => void submit()}>
                        Mark not affected
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** The finding as a wide sheet over the Security page. */
export function FindingSheet({
    id,
    onOpenChange,
}: {
    id: string | null;
    onOpenChange: (open: boolean) => void;
}) {
    const client = useQueryClient();
    const { data } = useFindingDetail(id);
    const refresh = () => {
        void client.invalidateQueries({ queryKey: securityKeys.all });
    };

    return (
        <SidePanel
            open={id !== null}
            onOpenChange={onOpenChange}
            size="lg"
            title={data ? data.headline : 'Finding'}
            description={data ? data.finding.advisory : undefined}
        >
            {data ? (
                <FindingDetailBody
                    detail={data}
                    onChanged={refresh}
                    menu={<FindingMenu detail={data} onChanged={refresh} />}
                />
            ) : (
                <div
                    aria-hidden="true"
                    className="m-5 h-40 animate-skeleton-in rounded-xl bg-recessed"
                />
            )}
        </SidePanel>
    );
}
