import type { ReactNode } from 'react';
import { AgentSetup } from '@/features/ai-agents/agent-setup';

const LABELS: [App.Enums.ApiAbility, string][] = [
    ['read', 'Read'],
    ['deploy', 'Deploy'],
    ['env:read', 'Read variables'],
    ['env:write', 'Change variables'],
    ['secrets:read', 'Read secret values'],
    ['domains:write', 'Manage domains'],
    ['data:transfer', 'Import and export data'],
    ['run', 'Run commands'],
    ['fix', 'Apply suggested fixes'],
];

function team(
    role: App.Enums.TeamRole,
    allowed: App.Enums.ApiAbility[],
): App.Data.Api.ApiTeamOptionData {
    return {
        id: 'team_01',
        name: 'Acme',
        role,
        current: true,
        abilities: LABELS.map(([value, label]) => ({
            value,
            label,
            description: `${label}.`,
            available: allowed.includes(value),
            default: [
                'read',
                'deploy',
                'env:read',
                'env:write',
                'fix',
            ].includes(value),
            locked: value === 'read',
            chosenByName: false,
        })),
    };
}

const CLI_INSTALL =
    'curl -fsSL https://github.com/vantezzen/launchroom/releases/latest/download/cli.sh | sh';
const MCP_URL = 'https://launchroom.example.com/mcp';

function Frame({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <p className="type-small text-muted-foreground">{label}</p>
            <div className="flex max-w-[760px] flex-col gap-6">{children}</div>
        </div>
    );
}

/**
 * The MCP page's setup (docs/16 §7.6): an owner (under the CLI, every
 * permission and the "Let it run commands" switch), a developer (no
 * commands) and a viewer whose dashboard has no HTTPS yet.
 */
export default function AiAgentStates() {
    return (
        <div className="grid gap-10">
            <Frame label="An owner or admin: the agent's access with the run switch">
                <AgentSetup
                    team={team(
                        'owner',
                        LABELS.map(([value]) => value),
                    )}
                    mcpUrl={MCP_URL}
                    cliInstall={CLI_INSTALL}
                />
            </Frame>
            <Frame label="A developer: commands aren't available to the role">
                <AgentSetup
                    team={team('developer', [
                        'read',
                        'deploy',
                        'env:read',
                        'env:write',
                        'fix',
                    ])}
                    mcpUrl={MCP_URL}
                    cliInstall={CLI_INSTALL}
                />
            </Frame>
            <Frame label="A viewer on a dashboard without HTTPS">
                <AgentSetup
                    team={team('viewer', ['read'])}
                    mcpUrl="http://203.0.113.7:8080/mcp"
                    cliInstall={CLI_INSTALL}
                />
            </Frame>
        </div>
    );
}
