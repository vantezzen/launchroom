import { Head, Link } from '@inertiajs/react';
import { Bot, ChevronRight, Plug, SquareTerminal } from 'lucide-react';
import type { ReactNode } from 'react';
import {
    CliCard,
    PersonalTokensCard,
} from '@/features/api-tokens/personal-tokens';
import { DeployHooksCard } from '@/features/deploy-hooks/deploy-hooks-card';
import { RobotTokensCard } from '@/features/robot-tokens/robot-tokens-card';
import SettingsLayout from '@/features/settings/settings-layout';
import { mcpServer } from '@/routes';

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
        icon: Plug,
        title: 'For an AI app',
        text: 'Connect Claude, Cursor and others on the MCP page.',
    },
] as const;

const TILE =
    'group flex items-start gap-3 rounded-xl border bg-card p-4 shadow-card transition-colors duration-fast hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:flex-col sm:gap-2.5';

/**
 * "Which one do I need?" (D124): two jump links, and the MCP page for AI
 * apps.
 */
function Guide({ hasCi }: { hasCi: boolean }) {
    return (
        <nav
            aria-label="Which one you need"
            className="grid gap-2 sm:grid-cols-3"
        >
            {GUIDE.filter((entry) => hasCi || entry.id !== 'ci').map(
                ({ id, icon: Icon, title, text }) => {
                    const content = (
                        <>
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
                        </>
                    );

                    return id === 'agents' ? (
                        <Link key={id} href={mcpServer()} className={TILE}>
                            {content}
                        </Link>
                    ) : (
                        <a key={id} href={`#${id}`} className={TILE}>
                            {content}
                        </a>
                    );
                },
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

/**
 * Settings → Tokens & CLI (D124, docs/16 §1.3): every way in from outside
 * the dashboard on one page, by who uses it, with the CLI install shown
 * once. Replaces the API tokens and Robot tokens pages (their URLs
 * redirect to the matching section). AI apps have the MCP page.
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
        </>
    );
}

Tokens.layout = SettingsLayout;
