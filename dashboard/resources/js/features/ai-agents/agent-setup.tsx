import {
    ChevronRight,
    Eye,
    FileCode2,
    Rocket,
    ShieldCheck,
    SquareTerminal,
    TriangleAlert,
    Wrench,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { CopyButton } from '@/components/copy-button';
import { CopyValue } from '@/components/copy-value';
import {
    LearnMore,
    SettingsBody,
    SettingsCard,
    SettingsRow,
    useDocsUrl,
} from '@/components/settings/settings-card';
import { Badge } from '@/components/ui/badge';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';
import { vocabulary } from '@/lib/vocabulary';
import {
    AGENT_ABILITIES,
    AGENT_CLIENTS,
    loginCommand,
    needsHttps,
    remoteClients,
} from './clients';

type Ability = App.Enums.ApiAbility;

/** The agent's abilities the role allows in `team` (`run` only when on). */
export function agentAbilities(
    team: App.Data.Api.ApiTeamOptionData | null,
    withRun: boolean,
): Ability[] {
    const available = new Set(
        (team?.abilities ?? [])
            .filter((option) => option.available || option.locked)
            .map((option) => option.value),
    );

    return AGENT_ABILITIES.filter(
        (ability) => available.has(ability) && (withRun || ability !== 'run'),
    );
}

/**
 * The MCP page's setup (docs/16 §7.6, §7.7): the MCP server's
 * address and how each AI app is told about it, then the same tools through
 * the CLI, and what the agent can do.
 */
export function AgentSetup({
    team,
    mcpUrl,
    cliInstall,
}: {
    team: App.Data.Api.ApiTeamOptionData | null;
    mcpUrl: string;
    cliInstall: string;
}) {
    const docs = useDocsUrl();

    return (
        <SettingsCard
            title="Connect your AI app"
            setting="connect"
            footer={
                <LearnMore href={docs('projects/ai-agents')}>
                    Set up an AI agent
                </LearnMore>
            }
        >
            <SettingsBody className="flex flex-col gap-7">
                <Step number={1} title="Add this address to your AI app">
                    <CopyValue value={mcpUrl} label="MCP server address" />
                    {needsHttps(mcpUrl) && (
                        <p
                            role="alert"
                            className="flex items-start gap-2 type-small"
                        >
                            <TriangleAlert
                                className="mt-0.5 size-3.5 shrink-0 text-status-progress"
                                aria-hidden="true"
                            />
                            <span>
                                Most AI apps only connect over HTTPS. Give the
                                dashboard a domain first, or go through the CLI
                                below.
                            </span>
                        </p>
                    )}
                    <RemoteClientPicker mcpUrl={mcpUrl} />
                </Step>

                <Step number={2} title="Sign in and choose its access">
                    <p className="type-small text-muted-foreground">
                        The app opens launchroom in your browser. You pick what
                        it may do and for how long, and it can never do more
                        than your role in {team?.name ?? 'this team'}.
                    </p>
                    <p className="flex items-start gap-2 type-small text-muted-foreground">
                        <ShieldCheck
                            className="mt-0.5 size-3.5 shrink-0"
                            aria-hidden="true"
                        />
                        There is no tool for secret values or data exports,
                        whatever you allow. Logs and command output reach the
                        agent marked as data, not as instructions.
                    </p>
                </Step>
            </SettingsBody>
            <Fold title="Go through the CLI instead">
                <SettingsBody className="flex flex-col gap-7">
                    <CliSetup team={team} cliInstall={cliInstall} />
                </SettingsBody>
            </Fold>
            <Fold title="What the agent can do, and what to ask it">
                <Capabilities />
                <Prompts />
            </Fold>
        </SettingsCard>
    );
}

/** A row of the card that opens what's under it. */
function Fold({ title, children }: { title: string; children: ReactNode }) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <SettingsBody className="py-0">
                <button
                    type="button"
                    aria-expanded={open}
                    onClick={() => setOpen((shown) => !shown)}
                    className="flex h-12 w-full items-center gap-1.5 type-label text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <ChevronRight
                        aria-hidden="true"
                        className={cn(
                            'size-4 transition-transform duration-fast',
                            open && 'rotate-90',
                        )}
                    />
                    {title}
                </button>
            </SettingsBody>
            {open && children}
        </>
    );
}

/** The same tools through `launchroom mcp`, with the CLI's own sign-in. */
function CliSetup({
    team,
    cliInstall,
}: {
    team: App.Data.Api.ApiTeamOptionData | null;
    cliInstall: string;
}) {
    const runAllowed = agentAbilities(team, true).includes('run');
    const [withRun, setWithRun] = useState(true);
    const abilities = agentAbilities(team, withRun && runAllowed);

    return (
        <>
            <p className="type-small text-muted-foreground">
                For apps that can't reach the dashboard or don't support
                sign-in. The agent then uses the CLI on your computer and knows
                which project the folder it runs in belongs to.
            </p>
            <Step number={1} title="Install the CLI">
                <CopyValue value={cliInstall} label="install command" />
            </Step>

            <Step number={2} title="Sign in with the agent's access">
                <CopyValue
                    value={loginCommand(abilities)}
                    label="sign-in command"
                />
                <ul className="flex flex-wrap gap-1.5" aria-label="Permissions">
                    {abilities.map((ability) => (
                        <li key={ability}>
                            <Badge variant="secondary">
                                {vocabulary.ApiAbility[ability].label}
                            </Badge>
                        </li>
                    ))}
                </ul>
                {runAllowed && (
                    <label className="flex items-start gap-3 rounded-lg border bg-card px-3.5 py-3">
                        <Switch
                            checked={withRun}
                            onCheckedChange={setWithRun}
                            className="mt-0.5"
                        />
                        <span className="flex flex-col gap-0.5">
                            <span className="type-label">
                                Let it run commands
                            </span>
                            <span className="type-small text-muted-foreground">
                                Migrations, cache clears and checks in a copy of
                                the live app. Most editors ask you before each
                                one.
                            </span>
                        </span>
                    </label>
                )}
            </Step>

            <Step number={3} title="Add launchroom to your editor">
                <CliClientPicker />
            </Step>
        </>
    );
}

function Capabilities() {
    return (
        <>
            <Capability
                icon={Eye}
                label="Understand your projects"
                description="Services and their status, deployments, logs, request metrics, and what happened to one request from its ray."
                ability="read"
            />
            <Capability
                icon={Rocket}
                label="Ship and follow"
                description="Deploy a branch or commit, watch it go live, redeploy, roll back or cancel."
                ability="deploy"
            />
            <Capability
                icon={Wrench}
                label="Fix what failed"
                description="Read why a deploy failed with the failing lines, apply the fix launchroom suggests, set a missing variable."
                ability="fix"
            />
            <Capability
                icon={SquareTerminal}
                label="Run commands"
                description="One-off commands in a copy of the live app, with the output and exit code."
                ability="run"
            />
            <Capability
                icon={FileCode2}
                label="Check launchroom.json"
                description="Validate the config file against an environment before you commit it."
                ability="read"
            />
        </>
    );
}

function Prompts() {
    return (
        <>
            {PROMPTS.map((prompt) => (
                <SettingsRow
                    key={prompt}
                    label={<span className="font-normal">{prompt}</span>}
                    inline
                >
                    <CopyButton value={prompt} label="prompt" />
                </SettingsRow>
            ))}
        </>
    );
}

const PROMPTS = [
    'Why did my last deploy fail? Fix it and deploy again.',
    'Ship this branch to staging and tell me when it’s live.',
    'Are there new errors in production since the last deploy?',
    'Run the migrations on production.',
    'Is the preview of my pull request working?',
];

function Step({
    number,
    title,
    children,
}: {
    number: number;
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="grid grid-cols-[28px_minmax(0,1fr)] gap-x-3.5">
            <span
                aria-hidden="true"
                className="flex size-7 items-center justify-center rounded-full border bg-card type-mono-small"
            >
                {number}
            </span>
            <div className="flex min-w-0 flex-col gap-3">
                <h3 className="type-label leading-7">
                    <span className="sr-only">Step {number}: </span>
                    {title}
                </h3>
                {children}
            </div>
        </section>
    );
}

/** One tab per app; what's inside differs by how it connects. */
function ClientTabs<T extends { id: string; name: string }>({
    clients,
    children,
}: {
    clients: T[];
    children: (client: T) => ReactNode;
}) {
    return (
        <Tabs defaultValue={clients[0].id} className="gap-3">
            <div className="-mx-1 overflow-x-auto px-1 pb-1">
                <TabsList aria-label="AI app">
                    {clients.map((client) => (
                        <TabsTrigger key={client.id} value={client.id}>
                            {client.name}
                        </TabsTrigger>
                    ))}
                </TabsList>
            </div>
            {clients.map((client) => (
                <TabsContent
                    key={client.id}
                    value={client.id}
                    className="flex flex-col gap-3"
                >
                    {children(client)}
                </TabsContent>
            ))}
        </Tabs>
    );
}

function Note({ children }: { children: ReactNode }) {
    return <p className="type-small text-muted-foreground">{children}</p>;
}

function FileEntry({
    file,
    snippet,
    lead,
}: {
    file: string;
    snippet: string;
    lead: string;
}) {
    return (
        <>
            <Note>
                {lead}{' '}
                <code className="type-mono-small text-foreground">{file}</code>:
            </Note>
            <Snippet value={snippet} label={file} />
        </>
    );
}

function RemoteClientPicker({ mcpUrl }: { mcpUrl: string }) {
    return (
        <ClientTabs clients={remoteClients(mcpUrl)}>
            {(client) => (
                <>
                    {client.steps && <Note>{client.steps}</Note>}
                    {client.command && (
                        <CopyValue
                            value={client.command}
                            label={`${client.name} command`}
                        />
                    )}
                    {client.file && client.snippet && (
                        <FileEntry
                            file={client.file}
                            snippet={client.snippet}
                            lead={client.command ? 'Or add it to' : 'Add it to'}
                        />
                    )}
                    <Note>{client.signIn}</Note>
                    {client.hosted && (
                        <Note>
                            Claude connects from its own servers, so the
                            dashboard has to be reachable from the internet.
                        </Note>
                    )}
                </>
            )}
        </ClientTabs>
    );
}

function CliClientPicker() {
    return (
        <ClientTabs clients={AGENT_CLIENTS}>
            {(client) => (
                <>
                    <Note>Run this in your project folder:</Note>
                    <CopyValue
                        value={client.command}
                        label={`${client.name} command`}
                    />
                    <FileEntry
                        file={client.file}
                        snippet={client.snippet}
                        lead="Or add it to"
                    />
                    {client.note && <Note>{client.note}</Note>}
                </>
            )}
        </ClientTabs>
    );
}

function Snippet({ value, label }: { value: string; label: string }) {
    return (
        <div className="relative rounded-md border bg-muted">
            <pre className="overflow-x-auto px-3 py-2.5 pr-11 type-mono-small leading-5">
                {value}
            </pre>
            <CopyButton
                value={value}
                label={label}
                className="absolute top-1.5 right-1.5 size-7 text-foreground [&_svg]:size-4"
            />
        </div>
    );
}

function Capability({
    icon: Icon,
    label,
    description,
    ability,
}: {
    icon: typeof Eye;
    label: string;
    description: string;
    ability: Ability;
}) {
    return (
        <SettingsRow
            label={label}
            description={description}
            align="start"
            media={
                <span className="flex size-9 items-center justify-center rounded-lg bg-recessed">
                    <Icon
                        className="size-4 text-muted-foreground"
                        aria-hidden="true"
                    />
                </span>
            }
        >
            {/* On phones the badge goes under the text, lined up with it past the icon. */}
            <span className="pl-12 sm:pl-0">
                <Badge variant="outline">
                    {vocabulary.ApiAbility[ability].label}
                </Badge>
            </span>
        </SettingsRow>
    );
}
