import { Head } from '@inertiajs/react';
import { Bot, ChevronRight, Sparkles, SquareTerminal } from 'lucide-react';
import type { ReactNode } from 'react';
import { TimeAgo } from '@/components/time-ago';
import { AgentSetup } from '@/features/ai-agents/agent-setup';
import {
    CliCard,
    PersonalTokensCard,
} from '@/features/api-tokens/personal-tokens';
import { DeployHooksCard } from '@/features/deploy-hooks/deploy-hooks-card';
import { RobotTokensCard } from '@/features/robot-tokens/robot-tokens-card';
import SettingsLayout from '@/features/settings/settings-layout';
import { plural } from '@/lib/format';

type Ci = {
    teamName: string;
    robots: App.Data.Api.RobotTokenData[];
    hooks: App.Data.Api.DeployHookData[];
    canManage: boolean;
    abilities: App.Data.Api.ApiAbilityOptionData[];
    scopes: App.Data.Api.RobotScopeOptionData[];
    hookTargets: App.Data.Api.DeployHookTargetData[];
};

type Props = {
    tokens: App.Data.Api.ApiTokenData[];
    teamOptions: App.Data.Api.ApiTeamOptionData[];
    lifetimes: number[];
    defaultLifetime: number;
    apiUrl: string;
    cliInstall: string;
    /** Null without a current team the viewer can see robots of. */
    ci: Ci | null;
};

const GUIDE = [
    {
        id: 'you',
        icon: SquareTerminal,
        title: 'For you',
        text: 'The CLI on your computer, and tokens for your own scripts.',
    },
    {
        id: 'ci',
        icon: Bot,
        title: 'For CI',
        text: 'Robot tokens and deploy hooks that keep working when people leave.',
    },
    {
        id: 'agents',
        icon: Sparkles,
        title: 'For an AI agent',
        text: 'Connect Claude Code, Cursor or another editor through the CLI.',
    },
] as const;

/** "Which one do I need?" as three jump links (D124). */
function Guide({ hasCi }: { hasCi: boolean }) {
    return (
        <nav
            aria-label="Which one you need"
            className="grid gap-2 sm:grid-cols-3"
        >
            {GUIDE.filter((entry) => hasCi || entry.id !== 'ci').map(
                ({ id, icon: Icon, title, text }) => (
                    <a
                        key={id}
                        href={`#${id}`}
                        className="group flex items-start gap-3 rounded-xl border bg-card p-4 shadow-card transition-colors duration-fast hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:flex-col sm:gap-2.5"
                    >
                        <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-recessed">
                            <Icon
                                aria-hidden="true"
                                className="size-4 text-muted-foreground"
                            />
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span className="flex items-center gap-1 type-label">
                                {title}
                                <ChevronRight
                                    aria-hidden="true"
                                    className="size-3.5 text-faint transition-transform duration-fast group-hover:translate-x-0.5"
                                />
                            </span>
                            <span className="type-small text-muted-foreground">
                                {text}
                            </span>
                        </span>
                    </a>
                ),
            )}
        </nav>
    );
}

/** One audience: a quiet eyebrow heading over its cards. */
function Audience({
    id,
    title,
    lead,
    children,
}: {
    id: string;
    title: string;
    lead: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            id={id}
            aria-labelledby={`${id}-title`}
            className="flex scroll-mt-24 flex-col gap-6"
        >
            <header className="flex flex-col gap-1 border-t pt-6">
                <h2 id={`${id}-title`} className="type-title">
                    {title}
                </h2>
                <p className="type-body text-muted-foreground">{lead}</p>
            </header>
            {children}
        </section>
    );
}

/** "2 signed in from the CLI, last used 3 minutes ago": agents use these. */
function CliSignIns({ tokens }: { tokens: App.Data.Api.ApiTokenData[] }) {
    const cli = tokens.filter((token) => token.client === 'cli');
    const last = cli
        .map((token) => token.lastUsedAt)
        .filter((at): at is string => at !== null)
        .sort()
        .at(-1);

    if (cli.length === 0) {
        return <>Agents use your CLI sign-in, so nothing is connected yet.</>;
    }

    return (
        <>
            Agents use your CLI sign-in. You have{' '}
            {plural(cli.length, 'CLI sign-in')}
            {last !== undefined && (
                <>
                    , last used <TimeAgo value={last} />
                </>
            )}
            . Revoke one under Your tokens.
        </>
    );
}

/**
 * Settings → Tokens & CLI (D124, docs/16 §1.3): every way in from outside
 * the dashboard on one page, by who uses it, with the CLI install shown
 * once. Replaces the API tokens, Robot tokens and AI agents pages (their
 * URLs redirect to the matching section).
 */
export default function Tokens({
    tokens,
    teamOptions,
    lifetimes,
    defaultLifetime,
    apiUrl,
    cliInstall,
    ci,
}: Props) {
    const team =
        teamOptions.find((entry) => entry.current) ?? teamOptions[0] ?? null;

    return (
        <>
            <Head title="Tokens & CLI" />

            <Guide hasCi={ci !== null} />

            <Audience
                id="you"
                title="For you"
                lead="Your terminal and your own scripts. These act as you and stop when you leave a team."
            >
                <CliCard cliInstall={cliInstall} />
                <PersonalTokensCard
                    tokens={tokens}
                    teams={teamOptions}
                    lifetimes={lifetimes}
                    defaultLifetime={defaultLifetime}
                    apiUrl={apiUrl}
                />
            </Audience>

            {ci !== null && (
                <Audience
                    id="ci"
                    title="For CI"
                    lead={`Deploy jobs and outside services. These belong to ${ci.teamName}, not to one person.`}
                >
                    <RobotTokensCard
                        tokens={ci.robots}
                        teamName={ci.teamName}
                        canManage={ci.canManage}
                        abilities={ci.abilities}
                        scopes={ci.scopes}
                        lifetimes={lifetimes}
                        defaultLifetime={defaultLifetime}
                        apiUrl={apiUrl}
                    />
                    <DeployHooksCard
                        hooks={ci.hooks}
                        targets={ci.hookTargets}
                        canManage={ci.canManage}
                    />
                </Audience>
            )}

            <Audience
                id="agents"
                title="For an AI agent"
                lead={<CliSignIns tokens={tokens} />}
            >
                <AgentSetup team={team} cliInstall={cliInstall} cliAbove />
            </Audience>
        </>
    );
}

Tokens.layout = SettingsLayout;
