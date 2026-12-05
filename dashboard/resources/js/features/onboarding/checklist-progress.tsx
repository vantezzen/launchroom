import { Link } from '@inertiajs/react';
import { ArrowRight, Check, ChevronRight, Globe, UserPlus } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { PageHeader } from '@/components/patterns/page';
import { serverStatus } from '@/components/status';
import { DoneRing } from '@/components/steps/step-card';
import { Button } from '@/components/ui/button';
import services from '@/routes/projects/services';
import { index as serversIndex, show as serverShow } from '@/routes/servers';
import { edit as teamSettings } from '@/routes/team';

type Progress = App.Data.Instance.OnboardingProgressData;
type Step = App.Data.Instance.OnboardingStepData;
type Server = App.Data.Servers.ServerData;

/** "fra-2 and hel-1": up to three names joined in a sentence. */
function names(list: string[]): string {
    return list.length === 1
        ? list[0]
        : `${list.slice(0, -1).join(', ')} and ${list[list.length - 1]}`;
}

/**
 * What the hero says when servers stopped reporting (U07): never "ready"
 * beside a down server. One server names itself and its state; several are
 * counted, with Open going to the server or the Servers page.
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
            title: `${first.name} needs a look`,
            line: `It is ${word}, so apps on it may be offline.`,
            href: serverShow(first.id).url,
            action: `Open ${first.name}`,
        };
    }

    const named = servers.map((server) => server.name);
    const more = count - named.length;

    return {
        title: `${count} servers need a look`,
        line: `${names(more > 0 ? [...named, `${more} more`] : named)} stopped reporting, so apps on them may be offline.`,
        href: serversIndex().url,
        action: 'Open Servers',
    };
}

/**
 * Get started's hero (direction §9.12, D109): the ring counts done steps
 * only, so the words and the ring agree. Three states: steps left, only
 * optional (skipped) steps left, complete; a down server replaces the words
 * in any of them (U07). A team owner's checklist talks about the team.
 */
export function OnboardingHero({
    progress,
    projectPending,
    untilFirstApp,
    serverName,
    scope = 'instance',
    downServers = [],
    downServerCount = 0,
}: {
    progress: Progress;
    projectPending: boolean;
    /** Open steps up to and including the first app (default: all left). */
    untilFirstApp?: number;
    serverName?: string;
    scope?: App.Enums.Instance.OnboardingScope;
    downServers?: Server[];
    downServerCount?: number;
}) {
    const left = progress.total - progress.done - progress.skipped;
    const toApp = untilFirstApp ?? left;
    const down = downHeadline(downServers, downServerCount);
    const subject = scope === 'team' ? 'Your team' : 'Your launchroom';

    return (
        <PageHeader
            variant="display"
            title={
                down
                    ? down.title
                    : progress.complete
                      ? 'You’re all set.'
                      : progress.settled
                        ? `${subject} is ready.`
                        : scope === 'team'
                          ? 'Get your team deploying.'
                          : 'Your launchroom is up.'
            }
            description={
                down
                    ? down.line
                    : progress.complete
                      ? undefined
                      : progress.settled
                        ? `${progress.done} of ${progress.total} done, ${progress.skipped} optional left.`
                        : projectPending
                          ? `${toApp} short ${toApp === 1 ? 'step' : 'steps'} until your first app is live${serverName ? ` on ${serverName}` : ''}.`
                          : left === 1
                            ? 'One more step and you’re done.'
                            : `${left} steps left. Nothing here is urgent.`
            }
            actions={
                <DoneRing
                    done={progress.done}
                    total={progress.total}
                    size={64}
                />
            }
            className="flex-row items-center justify-between"
        >
            {down && (
                <div className="pt-2">
                    <Button asChild variant="outline" size="sm">
                        <Link href={down.href}>
                            {down.action}
                            <ArrowRight aria-hidden="true" />
                        </Link>
                    </Button>
                </div>
            )}
        </PageHeader>
    );
}

const DONE_NAMES: Record<App.Enums.Instance.OnboardingStep, string> = {
    server: 'server',
    project: 'first app',
    domain: 'your domain',
    github: 'deploys on push',
    backups: 'backups',
};

/** "Server, first app and backups are set up": the done steps in one row. */
export function DoneSummary({ steps }: { steps: Step[] }) {
    const done = steps
        .filter((step) => step.status === 'done')
        .map((step) => DONE_NAMES[step.id]);

    if (done.length === 0) {
        return null;
    }

    const list = names(done);

    return (
        <li className="flex items-center gap-4 rounded-xl border bg-card px-5 py-4 shadow-card">
            <Check
                aria-hidden="true"
                className="size-5 shrink-0 text-status-ok"
            />
            <span className="type-body">
                {list.charAt(0).toUpperCase() + list.slice(1)}{' '}
                {done.length === 1 ? 'is' : 'are'} set up.
            </span>
        </li>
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
 * "What's next" (D109, U07): a quiet card once the checklist has nothing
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
                What’s next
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
