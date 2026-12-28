import { Link } from '@inertiajs/react';
import { ChevronRight, Globe, TriangleAlert, UserPlus } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { PageHeader } from '@/components/patterns/page';
import { serverStatus } from '@/components/status';
import { DoneRing } from '@/components/steps/step-card';
import services from '@/routes/projects/services';
import { index as serversIndex, show as serverShow } from '@/routes/servers';
import { edit as teamSettings } from '@/routes/team';

type Progress = App.Data.Instance.OnboardingProgressData;
type Server = App.Data.Servers.ServerData;

/** "fra-2 and hel-1": up to three names joined in a sentence. */
function names(list: string[]): string {
    return list.length === 1
        ? list[0]
        : `${list.slice(0, -1).join(', ')} and ${list[list.length - 1]}`;
}

/**
 * What the page says when servers stopped reporting (U07). One server
 * names itself and its state; several are counted, with Open going to the
 * server or the Servers page.
 */
export function downHeadline(
    servers: Server[],
    count: number,
): { title: string; line: string; href: string; action: string } | null {
    const first = servers[0];

    if (count === 0 || !first) {
        return null;
    }

    if (count === 1) {
        const word = serverStatus[first.status].label.toLowerCase();

        return {
            title: `${first.name} needs attention`,
            line: `It is ${word}, so apps on it may be offline.`,
            href: serverShow(first.id).url,
            action: `Open ${first.name}`,
        };
    }

    const named = servers.map((server) => server.name);
    const more = count - named.length;

    return {
        title: `${count} servers need attention`,
        line: `${names(more > 0 ? [...named, `${more} more`] : named)} stopped reporting, so apps on them may be offline.`,
        href: serversIndex().url,
        action: 'Open Servers',
    };
}

/**
 * Get started's hero (direction §9.12, D109): the ring counts done steps
 * only, so the words and the ring agree. Three states: steps left, only
 * optional (skipped) steps left, complete. The title stays about getting
 * started; servers that are down get their own row (`DownServers`, D181).
 */
export function OnboardingHero({
    progress,
    projectPending,
    untilFirstApp,
    serverName,
}: {
    progress: Progress;
    projectPending: boolean;
    /** Open steps up to and including the first app (default: all left). */
    untilFirstApp?: number;
    serverName?: string;
}) {
    const left = progress.total - progress.done - progress.skipped;
    const toApp = untilFirstApp ?? left;

    return (
        <PageHeader
            variant="display"
            title={
                progress.complete || progress.settled
                    ? 'Setup complete'
                    : 'Get started'
            }
            description={
                progress.complete
                    ? `launchroom takes care of ${serverName ?? 'your server'} and your apps from here.`
                    : progress.settled
                      ? `${progress.done} of ${progress.total} done, ${progress.skipped} optional left.`
                      : projectPending
                        ? `${toApp} ${toApp === 1 ? 'step' : 'steps'} until your first app is live${serverName ? ` on ${serverName}` : ''}.`
                        : `Your first app is live. ${left} optional ${left === 1 ? 'step' : 'steps'} left.`
            }
            actions={
                <DoneRing
                    done={progress.done}
                    total={progress.total}
                    size={64}
                />
            }
            className="flex-row items-center justify-between"
        />
    );
}

/** Servers that stopped reporting (U07), as one row under the hero. */
export function DownServers({
    servers,
    count,
}: {
    servers: Server[];
    count: number;
}) {
    const down = downHeadline(servers, count);

    return down === null ? null : (
        <Link
            href={down.href}
            className="group flex items-center gap-4 rounded-xl border bg-card px-5 py-3.5 shadow-card transition-colors duration-fast hover:border-border-strong focus-visible:ring-2 focus-visible:ring-signal focus-visible:ring-offset-2 focus-visible:outline-none"
        >
            <span className="flex size-8 shrink-0 items-center justify-center">
                <TriangleAlert
                    aria-hidden="true"
                    className="size-4 text-status-progress"
                />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-body font-medium">{down.title}</span>
                <span className="type-small text-muted-foreground">
                    {down.line}
                </span>
            </span>
            <span className="hidden shrink-0 type-small text-muted-foreground sm:block">
                {down.action}
            </span>
            <ChevronRight
                aria-hidden="true"
                className="size-4 shrink-0 text-faint transition-transform duration-fast group-hover:translate-x-0.5"
            />
        </Link>
    );
}

type NextRow = {
    key: string;
    icon: LucideIcon;
    title: string;
    line: string;
    href: string;
};

/**
 * "Next steps" (D109, U07): a quiet card once the checklist has nothing
 * required left, with only real next steps the server says the owner may
 * take (a domain for the first app, a teammate). Nothing to offer, no card.
 */
export function WhatsNext({
    next,
    firstApp,
}: {
    next: App.Data.Instance.OnboardingNextData;
    firstApp: App.Data.Instance.FirstAppData | null;
}) {
    const rows: NextRow[] = [
        ...(next.customDomain && firstApp
            ? [
                  {
                      key: 'domain',
                      icon: Globe,
                      title: `Add a domain to ${firstApp.serviceName}`,
                      line: `Give ${firstApp.serviceName} an address like shop.example.com.`,
                      href: services.section({
                          project: firstApp.projectId,
                          environment: firstApp.environmentId,
                          service: firstApp.serviceId,
                          section: 'domains',
                      }).url,
                  },
              ]
            : []),
        ...(next.invite
            ? [
                  {
                      key: 'invite',
                      icon: UserPlus,
                      title: 'Invite a teammate',
                      line: 'Deploys, logs and alerts are shared with everyone in the team.',
                      href: teamSettings().url,
                  },
              ]
            : []),
    ];

    if (rows.length === 0) {
        return null;
    }

    const row =
        'group flex w-full items-center gap-4 px-5 py-4 text-left transition-colors duration-fast hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none focus-visible:ring-inset';

    return (
        <section aria-labelledby="whats-next" className="flex flex-col gap-3.5">
            <h2 id="whats-next" className="type-heading">
                Next steps
            </h2>
            <ul className="divide-y overflow-hidden rounded-xl border bg-card shadow-card">
                {rows.map((item) => {
                    const Icon = item.icon;
                    const content = (
                        <>
                            <span className="flex size-8 shrink-0 items-center justify-center rounded-lg border bg-recessed">
                                <Icon
                                    aria-hidden="true"
                                    className="size-4 text-muted-foreground"
                                />
                            </span>
                            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span className="type-body font-medium">
                                    {item.title}
                                </span>
                                <span className="type-small text-muted-foreground">
                                    {item.line}
                                </span>
                            </span>
                            <ChevronRight
                                aria-hidden="true"
                                className="size-4 shrink-0 text-faint transition-transform duration-fast group-hover:translate-x-0.5"
                            />
                        </>
                    );

                    return (
                        <li key={item.key}>
                            <Link href={item.href} className={row}>
                                {content}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
