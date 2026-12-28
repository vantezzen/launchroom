import { parseArgv } from '@/lib/argv';
import { scheduleProblem } from '@/features/service-settings/schedule-value';
import type { ScheduleValue } from '@/features/service-settings/schedule-value';

/** A worker or cron job as typed: ProcessFields edits it, the form around it sends it. */
export type ProcessValue = {
    kind: 'worker' | 'cron';
    name: string;
    /** As typed; `parseArgv` (lib/argv) turns it into the argv that is stored. */
    command: string;
    /** Cron jobs only. */
    schedule: ScheduleValue;
};

export type ProcessErrors = Partial<
    Record<'name' | 'command' | 'schedule', string>
>;

export function newProcess(kind: ProcessValue['kind']): ProcessValue {
    return {
        kind,
        name: kind === 'worker' ? 'worker' : 'scheduler',
        command: '',
        schedule: undefined,
    };
}

/** What keeps the process from being added, per field. Empty: complete. */
export function processProblems(value: ProcessValue): ProcessErrors {
    const problems: ProcessErrors = {};
    const argv = parseArgv(value.command);

    if (value.name.trim() === '') {
        problems.name = 'Enter a name.';
    }

    if (argv === null) {
        problems.command = 'A quote is not closed.';
    } else if (argv.length === 0) {
        problems.command = 'Enter the command to run.';
    }

    const schedule =
        value.kind === 'cron' ? scheduleProblem(value.schedule) : null;

    if (schedule !== null) {
        problems.schedule = schedule;
    }

    return problems;
}

/** Name, command and (cron jobs) a chosen, valid schedule are there. */
export function isProcessComplete(value: ProcessValue): boolean {
    return Object.keys(processProblems(value)).length === 0;
}

type Example = { worker: string; cron: string };

const NODE: Example = {
    worker: 'node worker.js',
    cron: 'node scripts/cleanup.js',
};

/** By framework or language, in the spelling of glyph keys and labels alike. */
const EXAMPLES: Record<string, Example> = {
    laravel: {
        worker: 'php artisan queue:work --tries=3',
        cron: 'php artisan schedule:run',
    },
    symfony: {
        worker: 'php bin/console messenger:consume async',
        cron: 'php bin/console cache:pool:prune',
    },
    php: { worker: 'php worker.php', cron: 'php cleanup.php' },
    rails: { worker: 'bundle exec sidekiq', cron: 'bin/rails tmp:clear' },
    ruby: { worker: 'ruby worker.rb', cron: 'ruby cleanup.rb' },
    django: {
        worker: 'celery -A config worker',
        cron: 'python manage.py clearsessions',
    },
    python: { worker: 'python worker.py', cron: 'python cleanup.py' },
    bun: { worker: 'bun worker.ts', cron: 'bun scripts/cleanup.ts' },
    deno: {
        worker: 'deno run -A worker.ts',
        cron: 'deno run -A scripts/cleanup.ts',
    },
    node: NODE,
};

const PYTHON = ['fastapi', 'flask', 'litestar'];
const JAVASCRIPT = [
    'nextjs',
    'nuxt',
    'remix',
    'astro',
    'svelte',
    'sveltekit',
    'reactrouter',
    'express',
    'fastify',
    'nestjs',
    'hono',
    'vite',
];

/** A command such as the app's framework has: "php artisan schedule:run" for Laravel. */
export function exampleCommand(
    kind: ProcessValue['kind'],
    framework: string | null | undefined,
): string {
    const key = (framework ?? '').toLowerCase().replace(/[^a-z]/g, '');
    const example =
        EXAMPLES[key] ??
        (PYTHON.includes(key) ? EXAMPLES.python : undefined) ??
        (JAVASCRIPT.includes(key) ? NODE : undefined);

    return (
        example?.[kind] ?? (kind === 'worker' ? './worker' : './cleanup --old')
    );
}

/** Laravel's scheduler decides itself what is due, so it runs every minute. */
export function suggestedSchedule(command: string): string {
    return /\bartisan\s+schedule:run\b/.test(command)
        ? '* * * * *'
        : '0 3 * * *';
}
