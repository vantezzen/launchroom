/**
 * How an AI app is told the MCP server's address (docs/16 §7.7). It signs in
 * over OAuth in the browser, so nothing here holds a token.
 */
export type RemoteClient = {
    id: string;
    name: string;
    /** Where to click, for apps with a form instead of a command or file. */
    steps?: string;
    command?: string;
    file?: string;
    snippet?: string;
    /** How the sign-in starts once the server is added. */
    signIn: string;
    /** Connects from its maker's servers, so the dashboard must be public. */
    hosted?: boolean;
};

/**
 * Where each AI coding tool keeps its MCP servers and launchroom's entry
 * for it (docs/16 §7.6). The CLI's `launchroom mcp install` writes the same
 * entries (cli/internal/mcpclients); clients.test.ts holds this table to
 * its generated copy, protocol/fixtures/cli/mcp-clients.json. No entry holds a
 * token: `launchroom mcp` uses the CLI's own sign-in.
 */
export type AgentClient = {
    id: string;
    name: string;
    /** The one command that adds launchroom, run in the project. */
    command: string;
    /** The file the entry goes into. */
    file: string;
    snippet: string;
    /** A sentence for tools that need more than the snippet. */
    note?: string;
};

const ENTRY = { command: 'launchroom', args: ['mcp'] };

/** The file's shape with the entry on one line, as people write it. */
function wrap(key: string, entry: object): string {
    const fields = Object.entries(entry).map(
        ([name, value]) =>
            `"${name}": ${JSON.stringify(value).replaceAll('","', '", "')}`,
    );

    return `{\n  "${key}": {\n    "launchroom": { ${fields.join(', ')} }\n  }\n}`;
}

function mcpServers(entry: object = ENTRY): string {
    return wrap('mcpServers', entry);
}

export const AGENT_CLIENTS: AgentClient[] = [
    {
        id: 'claude-code',
        name: 'Claude Code',
        command: 'claude mcp add launchroom -- launchroom mcp',
        file: '.mcp.json',
        snippet: mcpServers(),
    },
    {
        id: 'cursor',
        name: 'Cursor',
        command: 'launchroom mcp install --client cursor --write',
        file: '.cursor/mcp.json',
        snippet: mcpServers(),
    },
    {
        id: 'vscode',
        name: 'VS Code',
        command: 'launchroom mcp install --client vscode --write',
        file: '.vscode/mcp.json',
        snippet: wrap('servers', { type: 'stdio', ...ENTRY }),
    },
    {
        id: 'codex',
        name: 'Codex',
        command: 'codex mcp add launchroom -- launchroom mcp',
        file: '~/.codex/config.toml',
        snippet:
            '[mcp_servers.launchroom]\ncommand = "launchroom"\nargs = ["mcp"]',
    },
    {
        id: 'windsurf',
        name: 'Windsurf',
        command: 'launchroom mcp install --client windsurf --write',
        file: '~/.codeium/windsurf/mcp_config.json',
        snippet: mcpServers(),
    },
    {
        id: 'gemini',
        name: 'Gemini CLI',
        command: 'launchroom mcp install --client gemini --write',
        file: '.gemini/settings.json',
        snippet: mcpServers(),
    },
    {
        id: 'claude-desktop',
        name: 'Claude Desktop',
        command: 'launchroom mcp install --client claude-desktop --write',
        file: 'claude_desktop_config.json',
        snippet: mcpServers({
            command: 'launchroom',
            args: ['mcp', '--dir', '/path/to/your/project'],
        }),
        note: 'Claude Desktop starts servers outside your project, so the entry names it with --dir. The install command fills in the folder you run it in.',
    },
];

export function remoteClients(url: string): RemoteClient[] {
    return [
        {
            id: 'claude-code',
            name: 'Claude Code',
            command: `claude mcp add --transport http launchroom ${url}`,
            file: '.mcp.json',
            snippet: mcpServers({ type: 'http', url }),
            signIn: 'Then type /mcp in Claude Code, pick launchroom and sign in.',
        },
        {
            id: 'claude',
            name: 'Claude',
            steps: 'In Claude on the web or the desktop app, open Settings → Connectors, choose “Add custom connector” and paste the address above.',
            signIn: 'Then choose Connect and sign in.',
            hosted: true,
        },
        {
            id: 'cursor',
            name: 'Cursor',
            file: '.cursor/mcp.json',
            snippet: mcpServers({ url }),
            signIn: 'Then open Cursor’s MCP settings and sign in to launchroom there.',
        },
        {
            id: 'vscode',
            name: 'VS Code',
            file: '.vscode/mcp.json',
            snippet: wrap('servers', { type: 'http', url }),
            signIn: 'Then start the server from that file. VS Code opens the sign-in.',
        },
        {
            id: 'codex',
            name: 'Codex',
            command: `codex mcp add launchroom --url ${url}`,
            file: '~/.codex/config.toml',
            snippet: `[mcp_servers.launchroom]\nurl = "${url}"`,
            signIn: 'Then run codex mcp login launchroom.',
        },
        {
            id: 'windsurf',
            name: 'Windsurf',
            file: '~/.codeium/windsurf/mcp_config.json',
            snippet: mcpServers({ serverUrl: url }),
            signIn: 'Then refresh the MCP servers in Windsurf. It opens the sign-in.',
        },
        {
            id: 'gemini',
            name: 'Gemini CLI',
            command: `gemini mcp add --transport http launchroom ${url}`,
            file: '.gemini/settings.json',
            snippet: mcpServers({ httpUrl: url }),
            signIn: 'Then type /mcp auth launchroom in Gemini CLI.',
        },
        {
            id: 'other',
            name: 'Another app',
            steps: 'Paste the address above where the app asks for a remote MCP server, and choose OAuth if it asks how to sign in.',
            signIn: 'An app without OAuth can send one of your tokens as a Bearer header instead.',
        },
    ];
}

/**
 * Why an AI app may not reach the address: most refuse plain http, except
 * on the same computer.
 */
export function needsHttps(url: string): boolean {
    const { protocol, hostname } = new URL(url);

    return (
        protocol !== 'https:' &&
        !['localhost', '127.0.0.1', '[::1]'].includes(hostname)
    );
}

/**
 * The access an agent gets (docs/16 §7.6): everything it needs to ship and
 * fix, never secret values or data exports. `run` can be left out.
 */
export const AGENT_ABILITIES: App.Enums.ApiAbility[] = [
    'read',
    'deploy',
    'fix',
    'env:read',
    'env:write',
    'run',
];

/** `launchroom login` with the agent's abilities preselected. */
export function loginCommand(abilities: App.Enums.ApiAbility[]): string {
    return `launchroom login --abilities ${abilities.join(',')}`;
}
