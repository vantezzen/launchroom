import { Link } from '@inertiajs/react';
import {
    ChevronRight,
    CircleCheck,
    Cpu,
    DatabaseBackup,
    LifeBuoy,
    LockKeyhole,
    Plus,
    RotateCw,
    Server,
    ShieldCheck,
    ShieldHalf,
    TriangleAlert,
    Undo2,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ElementType, ReactNode } from 'react';
import { DeviceImage } from '@/components/devices/device-image';
import { AttentionSummary } from '@/components/patterns/attention-summary';
import type { AttentionItem } from '@/components/patterns/attention-summary';
import { LearnMore } from '@/components/patterns/learn-more';
import { MetaLine } from '@/components/patterns/meta-line';
import { StatusIcon } from '@/components/status';
import { Button } from '@/components/ui/button';
import {
    roleIcons,
    roleLabels,
    ServerStatus,
} from '@/features/servers/server-status';
import { dayLabel, plural } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index as activityIndex } from '@/routes/activity';
import {
    create as serversCreate,
    index as serversIndex,
} from '@/routes/servers';
import { needsYouLabel } from './systems-badge';
import type { HandledView as View } from './use-system-status';

type Row = App.Data.Systems.HandledRowData;
type ServerData = App.Data.Systems.HandledServerData;
type Story = App.Data.Systems.RecoveryStoryData;

/** Servers drawn on the stage before the rest folds into "N more". */
const STAGE_SERVERS = 8;

const ROW_ICONS: Record<string, LucideIcon> = {
    backups: DatabaseBackup,
    certificates: LockKeyhole,
    security_updates: ShieldCheck,
    recoveries: RotateCw,
    hardening: ShieldHalf,
    watchdog: LifeBuoy,
    cpu: Cpu,
};

const STORY_ICONS: Record<App.Enums.Recoveries.RecoveryStoryKind, LucideIcon> =
    {
        unresponsive: RotateCw,
        crashed: RotateCw,
        rolled_back: Undo2,
        watchdog: LifeBuoy,
    };

const timeFormat = new Intl.DateTimeFormat(undefined, {
    hour: '2-digit',
    minute: '2-digit',
});

/** A device render's width for this many servers on the stage. */
function deviceSize(count: number): number {
    if (count <= 1) {
        return 216;
    }

    if (count === 2) {
        return 176;
    }

    return count === 3 ? 144 : 120;
}

function deviceStatus(
    status: App.Enums.ServerStatus,
): 'online' | 'unreachable' | 'offline' | 'pending' {
    switch (status) {
        case 'online':
            return 'online';
        case 'unreachable':
            return 'unreachable';
        case 'pending_approval':
            return 'pending';
        default:
            return 'offline';
    }
}

function attentionItems(
    items: App.Data.Attention.AttentionItemData[],
): AttentionItem[] {
    return items.map((item) => ({
        id: item.key,
        tone:
            item.state === 'failed'
                ? 'error'
                : item.state === 'warning'
                  ? 'warning'
                  : 'info',
        title: item.title,
        detail:
            [item.context, item.detail].filter(Boolean).join(': ') || undefined,
        href: item.href,
    }));
}

/**
 * The verdict at the top (design-system §13.9 "Status hero"): a tile in
 * the status tone, the verdict in large type, the numbers that back it.
 */
function Verdict({ view, Title }: { view: View; Title: ElementType }) {
    const { status } = view;
    const needs = status.state === 'needs_you';
    const empty = status.state === 'empty';
    const Icon = needs ? TriangleAlert : empty ? Server : CircleCheck;
    // While something needs you, the list below is the story: no facts.
    const facts = needs
        ? []
        : [
              view.servers.length > 0
                  ? plural(view.servers.length, 'server')
                  : null,
              ...view.rows
                  .filter(
                      (row) =>
                          row.value !== null &&
                          row.key !== 'hardening' &&
                          row.value !== '0',
                  )
                  .map((row) => `${row.value} ${row.unit ?? ''}`.trim()),
          ].filter((fact): fact is string => fact !== null);

    return (
        <div className="flex items-start gap-4">
            <span
                className={cn(
                    'flex size-12 shrink-0 items-center justify-center rounded-xl',
                    needs && 'bg-status-progress-soft text-status-progress',
                    empty && 'border bg-recessed text-muted-foreground',
                    !needs && !empty && 'bg-status-ok-soft text-status-ok',
                )}
            >
                <Icon aria-hidden="true" className="size-6" />
            </span>
            <div className="flex min-w-0 flex-col gap-1 pt-0.5">
                <Title className="type-stat text-foreground sm:type-title">
                    {needs
                        ? needsYouLabel(status.count)
                        : empty
                          ? 'Nothing running yet'
                          : 'All systems ok'}
                </Title>
                <p className="type-body text-muted-foreground">
                    {needs
                        ? 'The rest runs by itself, as below.'
                        : empty
                          ? 'Connect a server and launchroom starts looking after it.'
                          : 'Everything below runs by itself.'}
                </p>
                {facts.length > 0 && (
                    <MetaLine className="mt-1 type-small text-muted-foreground tabular-nums">
                        {facts.map((fact) => (
                            <span key={fact}>{fact}</span>
                        ))}
                    </MetaLine>
                )}
            </div>
        </div>
    );
}

function SectionHeading({
    children,
    action,
}: {
    children: ReactNode;
    action?: ReactNode;
}) {
    return (
        <div className="flex items-baseline justify-between gap-4">
            <h3 className="type-heading">{children}</h3>
            {action}
        </div>
    );
}

function QuietLink({ href, children }: { href: string; children: ReactNode }) {
    return (
        <Link
            href={href}
            className="inline-flex items-center gap-1 rounded-sm type-small text-muted-foreground transition-colors duration-fast hover:text-foreground focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
        >
            {children}
            <ChevronRight aria-hidden="true" className="size-3.5" />
        </Link>
    );
}

function ServerTile({ server, size }: { server: ServerData; size: number }) {
    return (
        <li className="min-w-0">
            <Link
                href={server.href}
                className="group flex h-full flex-col items-center gap-3 rounded-xl px-2 pt-4 pb-3 text-center transition-colors duration-fast hover:bg-hover/70 focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
            >
                <DeviceImage
                    device={server.device}
                    status={deviceStatus(server.status)}
                    size={size}
                    className="max-w-full"
                />
                <span className="flex max-w-full min-w-0 flex-col items-center gap-1">
                    <span className="max-w-full truncate type-label text-foreground">
                        {server.name}
                    </span>
                    <ServerStatus
                        status={server.status}
                        className="type-small text-muted-foreground"
                    />
                    <span className="flex items-center gap-1.5 text-faint">
                        {server.roles.map((role) => {
                            const RoleIcon = roleIcons[role];

                            return (
                                <RoleIcon
                                    key={role}
                                    aria-label={roleLabels[role]}
                                    role="img"
                                    className="size-3.5"
                                />
                            );
                        })}
                        {server.isControlPlane && (
                            <span className="type-small text-muted-foreground">
                                Dashboard
                            </span>
                        )}
                    </span>
                    {server.cpu && (
                        <span className="mt-1 inline-flex items-center gap-1.5 type-small text-muted-foreground">
                            <StatusIcon state={server.cpu.tone} />
                            {server.cpu.text}
                        </span>
                    )}
                </span>
            </Link>
        </li>
    );
}

/**
 * The servers as device renders on one recessed stage, the dashboard's
 * server first (design-system §7): pictures before words.
 */
function ServerStage({ servers }: { servers: ServerData[] }) {
    if (servers.length === 0) {
        return (
            <div className="flex flex-col items-center gap-4 rounded-xl border border-dashed bg-recessed px-6 py-8 text-center">
                <DeviceImage device="unknown" status="pending" size={168} />
                <p className="max-w-sm type-body text-muted-foreground">
                    Backups, certificates, restarts and rollbacks start once a
                    server is connected.
                </p>
                <Button asChild size="sm">
                    <Link href={serversCreate().url}>
                        <Plus aria-hidden="true" />
                        Add a server
                    </Link>
                </Button>
            </div>
        );
    }

    const shown = servers.slice(0, STAGE_SERVERS);
    const more = servers.length - shown.length;
    const size = deviceSize(shown.length);

    return (
        <div className="rounded-xl border bg-recessed p-2">
            <ul
                className={cn(
                    'grid gap-1',
                    shown.length === 1 && 'grid-cols-1',
                    shown.length === 2 && 'grid-cols-2',
                    shown.length === 3 && 'grid-cols-2 sm:grid-cols-3',
                    shown.length >= 4 && 'grid-cols-2 sm:grid-cols-4',
                )}
            >
                {shown.map((server) => (
                    <ServerTile key={server.id} server={server} size={size} />
                ))}
            </ul>
            {more > 0 && (
                <Link
                    href={serversIndex().url}
                    className="mt-1 flex h-10 items-center justify-center gap-1 rounded-lg type-label text-muted-foreground transition-colors duration-fast hover:bg-hover hover:text-foreground"
                >
                    {plural(more, 'more server')}
                    <ChevronRight aria-hidden="true" className="size-4" />
                </Link>
            )}
        </div>
    );
}

function HandledRow({ row }: { row: Row }) {
    const Icon = ROW_ICONS[row.key] ?? ShieldCheck;
    const idle = row.tone === 'idle';
    const value = row.value !== null && (
        <span className="flex shrink-0 items-baseline gap-1.5 sm:flex-col sm:items-end sm:gap-0">
            <span
                className={cn(
                    'type-stat tabular-nums',
                    idle ? 'text-muted-foreground' : 'text-foreground',
                )}
            >
                {row.value}
            </span>
            {row.unit && (
                <span className="type-small text-muted-foreground">
                    {row.unit}
                </span>
            )}
        </span>
    );

    return (
        <li className="flex items-start gap-4 px-4 py-4 sm:px-5">
            <span
                className={cn(
                    'flex size-9 shrink-0 items-center justify-center rounded-lg border bg-recessed',
                    idle ? 'text-faint' : 'text-foreground',
                )}
            >
                <Icon aria-hidden="true" className="size-[18px]" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <p className="flex items-center gap-2 type-body font-medium text-foreground">
                    {row.title}
                    {row.tone === 'warning' && <StatusIcon state="warning" />}
                </p>
                <p className="max-w-prose type-small text-muted-foreground">
                    {row.sentence}
                </p>
                {row.href && row.action && (
                    <span className="mt-0.5">
                        <QuietLink href={row.href}>{row.action}</QuietLink>
                    </span>
                )}
                {value && <span className="mt-1 sm:hidden">{value}</span>}
            </div>
            {value && <span className="hidden sm:flex">{value}</span>}
        </li>
    );
}

function storyTime(iso: string): string {
    const day = dayLabel(iso);
    const time = timeFormat.format(new Date(iso));

    return day === 'Today'
        ? time
        : `${time} ${day.toLowerCase() === 'yesterday' ? 'yesterday' : `on ${day}`}`;
}

function StoryRow({ story }: { story: Story }) {
    const Icon = STORY_ICONS[story.kind];
    const body = (
        <>
            <span className="flex size-7 shrink-0 items-center justify-center rounded-full border bg-card text-muted-foreground">
                <Icon aria-hidden="true" className="size-3.5" />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-body text-foreground">
                    {story.title} at{' '}
                    <time dateTime={story.at} className="tabular-nums">
                        {storyTime(story.at)}
                    </time>
                    .{' '}
                    <span className="text-muted-foreground">
                        {story.outcome}
                    </span>
                </span>
                {story.context && (
                    <span className="type-small text-faint">
                        {story.context}
                    </span>
                )}
            </span>
        </>
    );
    const row = 'flex items-start gap-3 px-4 py-3 sm:px-5';

    return (
        <li className="border-b last:border-b-0">
            {story.href ? (
                <Link
                    href={story.href}
                    className={cn(
                        row,
                        'transition-colors duration-fast hover:bg-hover focus-visible:bg-hover focus-visible:outline-none',
                    )}
                >
                    {body}
                </Link>
            ) : (
                <div className={row}>{body}</div>
            )}
        </li>
    );
}

/**
 * Handled for you (D167, docs/08 §26): the verdict, then what needs a
 * person (only when something does), the servers as device renders, what
 * runs without anyone, and this week's recoveries as finished stories.
 * Presentational: the dialog and the design gallery feed it.
 */
export function HandledView({
    view,
    Title = 'h2',
}: {
    view: View;
    /** The element of the verdict (the dialog passes its title). */
    Title?: ElementType;
}) {
    const needs = view.status.state === 'needs_you';
    const more = view.recoveryCount - view.recoveries.length;

    return (
        <div className="flex flex-col gap-8">
            <Verdict view={view} Title={Title} />

            {needs && (
                <AttentionSummary
                    title="Needs you"
                    items={attentionItems(view.status.items)}
                    total={view.status.count}
                    limit={5}
                />
            )}

            <section className="flex flex-col gap-3.5" aria-label="Servers">
                <SectionHeading
                    action={
                        view.servers.length > 0 && (
                            <QuietLink href={serversIndex().url}>
                                Open Servers
                            </QuietLink>
                        )
                    }
                >
                    {view.servers.length === 1 ? 'Your server' : 'Your servers'}
                </SectionHeading>
                <ServerStage servers={view.servers} />
            </section>

            <section className="flex flex-col gap-3.5">
                <SectionHeading>Runs by itself</SectionHeading>
                <ul className="flex flex-col divide-y overflow-hidden rounded-xl border bg-card shadow-card">
                    {view.rows.map((row) => (
                        <HandledRow key={row.key} row={row} />
                    ))}
                </ul>
            </section>

            {view.recoveries.length > 0 && (
                <section className="flex flex-col gap-3.5">
                    <SectionHeading
                        action={
                            <QuietLink
                                href={
                                    activityIndex({
                                        query: { kind: 'recoveries' },
                                    }).url
                                }
                            >
                                {more > 0
                                    ? `${more} more in Activity`
                                    : 'Open Activity'}
                            </QuietLink>
                        }
                    >
                        Fixed this week
                    </SectionHeading>
                    <ul className="flex flex-col overflow-hidden rounded-xl border bg-card shadow-card">
                        {view.recoveries.map((story) => (
                            <StoryRow key={story.id} story={story} />
                        ))}
                    </ul>
                </section>
            )}

            <p className="flex flex-wrap items-center gap-x-3 gap-y-1 type-small text-muted-foreground">
                What launchroom watches and repairs, and when it asks you.
                <LearnMore page="observability/handled-for-you" />
            </p>
        </div>
    );
}
