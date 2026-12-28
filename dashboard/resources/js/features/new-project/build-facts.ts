type Plan = App.Data.Canvas.DetectedPlanData;

/** Text and code of a sentence, in order; `title` is the whole command. */
export type FactPart = string | { code: string; title?: string };

export type BuildFact = {
    kind: 'build' | 'serve' | 'start' | 'check' | 'image' | 'release';
    label: string;
    parts: FactPart[];
};

/** What somebody typed over the detection. */
export type Overrides = {
    install: string | null;
    build: string | null;
    start: string | null;
    port: number | null;
};

/** Files that say what an app is, by the runtime of the file list. */
const MANIFESTS: Record<string, string> = {
    node: 'package.json',
    php: 'composer.json',
    ruby: 'the Gemfile',
    go: 'go.mod',
    rust: 'Cargo.toml',
    deno: 'deno.json',
    docker: 'the Dockerfile',
};

export function manifestOf(
    runtime: string,
    packageManager?: string | null,
): string | null {
    return runtime === 'python' && packageManager
        ? packageManager.startsWith('pip')
            ? 'requirements.txt'
            : 'pyproject.toml'
        : (MANIFESTS[runtime] ?? null);
}

/** Steps that prepare folders or tools around the command people know. */
const PLUMBING =
    /^(?:mkdir|chmod|chown|cp|mv|find|touch|export|cd|if|then|else|fi|rm)\b|\/opt\/launchroom\//;

/** The commands of a shell line without the preparation around them. */
function mainCommands(line: string): string[] {
    const commands = line
        .split('&&')
        .map((part) =>
            part
                .trim()
                .replace(/^(?:[A-Z_][A-Z0-9_]*=\S* +)+/, '')
                .replace(/^exec +/, ''),
        )
        .filter((part) => part !== '' && !PLUMBING.test(part));

    return commands.length > 0 ? commands : [line.trim()];
}

function shorten(command: string): string {
    return command.length > 48 ? `${command.slice(0, 47).trimEnd()}…` : command;
}

function code(line: string, which: 'first' | 'last' = 'first'): FactPart {
    const commands = mainCommands(line);
    const command = shorten(
        which === 'first' ? commands[0] : commands[commands.length - 1],
    );

    return command === line
        ? { code: command }
        : { code: command, title: line };
}

/** "Node 22" and "PHP 8.4": the part of a version people choose. */
export function shortRuntime(runtime: string): string {
    const [name, version = ''] = runtime.split(' ');
    const parts = version.split('.');

    return [
        name,
        parts.slice(0, name === 'Node' || name === 'Java' ? 1 : 2).join('.'),
    ]
        .filter(Boolean)
        .join(' ');
}

/** Whether the build ends in files that are served without a process of their own. */
export function isStaticSite(plan: Plan): boolean {
    return plan.startCommand?.startsWith('caddy run ') ?? false;
}

/** How the app is built, started and checked, in plain words. */
export function buildFacts(plan: Plan, overrides: Overrides): BuildFact[] {
    const facts: BuildFact[] = [];
    const build = overrides.build ?? plan.buildCommand;
    const manager = plan.packageManager?.split(' ')[0] ?? null;

    if (plan.builder === 'dockerfile') {
        facts.push({
            kind: 'build',
            label: 'Build',
            parts: ['Builds the ', { code: 'Dockerfile' }],
        });
    } else {
        const parts: FactPart[] = overrides.install
            ? ['Runs ', code(overrides.install)]
            : manager
              ? [`Installs with ${manager}`]
              : [];

        if (build) {
            parts.push(
                overrides.install && parts.length > 0
                    ? ', then '
                    : parts.length > 0
                      ? ' and runs '
                      : 'Runs ',
                code(build),
            );
        }

        if (parts.length > 0) {
            facts.push({ kind: 'build', label: 'Build', parts });
        }
    }

    if (isStaticSite(plan) && overrides.start === null) {
        return [
            ...facts,
            {
                kind: 'serve',
                label: 'Serve',
                parts: ['The built files, without a server process'],
            },
        ];
    }

    if (plan.releaseCommand) {
        facts.push({
            kind: 'release',
            label: 'Release',
            parts: [
                'Runs ',
                code(plan.releaseCommand),
                ' before each new version starts',
            ],
        });
    }

    const start = overrides.start ?? plan.startCommand;
    const runtime = plan.runtime ? ` on ${shortRuntime(plan.runtime)}` : '';

    if (start) {
        facts.push({
            kind: 'start',
            label: 'Start',
            parts: start.endsWith('start-container.sh')
                ? [`Starts the web server${runtime}`]
                : ['Runs ', code(start, 'last'), ...(runtime ? [runtime] : [])],
        });
    } else if (plan.builder === 'dockerfile') {
        facts.push({
            kind: 'start',
            label: 'Start',
            parts: ['Runs the command of the Dockerfile'],
        });
    }

    const port = overrides.port ?? plan.port;

    if (port !== null) {
        facts.push({
            kind: 'check',
            label: 'Check',
            parts: [
                'Waits for an answer ',
                ...(plan.healthPath && plan.healthPath !== '/'
                    ? ['at ', { code: plan.healthPath }, ' ']
                    : []),
                'on port ',
                { code: String(port) },
                ' before it goes live',
            ],
        });
    }

    return facts;
}
