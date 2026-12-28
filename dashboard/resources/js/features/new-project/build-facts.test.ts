import { expect, test } from 'vite-plus/test';
import { buildFacts, shortRuntime } from './build-facts';
import type { BuildFact, Overrides } from './build-facts';

const none: Overrides = { install: null, build: null, start: null, port: null };
const plan = (values: Partial<App.Data.Canvas.DetectedPlanData>) =>
    ({
        builder: 'railpack',
        packageManager: null,
        buildCommand: null,
        startCommand: null,
        port: null,
        healthPath: null,
        runtime: null,
        ...values,
    }) as App.Data.Canvas.DetectedPlanData;
const text = (facts: BuildFact[]) =>
    facts.map(
        (fact) =>
            `${fact.label}: ${fact.parts.map((part) => (typeof part === 'string' ? part : `\`${part.code}\``)).join('')}`,
    );

test('a Node app', () => {
    expect(
        text(
            buildFacts(
                plan({
                    packageManager: 'pnpm 9.12.0',
                    buildCommand:
                        'pnpm run build && node /opt/launchroom/next-adapter/dist/cli.js',
                    startCommand: 'node build',
                    runtime: 'Node 22.11.0',
                    port: 3000,
                    healthPath: '/',
                }),
                none,
            ),
        ),
    ).toEqual([
        'Build: Installs with pnpm and runs `pnpm run build`',
        'Start: Runs `node build` on Node 22',
        'Check: Waits for an answer on port `3000` before it goes live',
    ]);
});

test('preparation around the command is left out, the whole line stays as title', () => {
    const buildCommand =
        'if command -v uv >/dev/null 2>&1; then uv pip install x; else pip install x; fi && A=b python manage.py collectstatic --noinput';
    const facts = buildFacts(
        plan({
            packageManager: 'pip',
            buildCommand,
            startCommand:
                'python manage.py migrate --noinput && exec gunicorn app.wsgi',
            runtime: 'Python 3.13.1',
        }),
        none,
    );

    expect(text(facts)).toEqual([
        'Build: Installs with pip and runs `python manage.py collectstatic --noinput`',
        'Start: Runs `gunicorn app.wsgi` on Python 3.13',
    ]);
    expect(facts[0].parts[2]).toMatchObject({ title: buildCommand });
});

test('a static site has no start command, PHP starts its web server', () => {
    expect(
        text(
            buildFacts(
                plan({
                    packageManager: 'npm',
                    buildCommand: 'npm run build',
                    startCommand: 'caddy run --config /Caddyfile',
                    port: 8080,
                }),
                none,
            ),
        ),
    ).toEqual([
        'Build: Installs with npm and runs `npm run build`',
        'Serve: The built files, without a server process',
    ]);
    expect(
        text(
            buildFacts(
                plan({
                    startCommand: '/start-container.sh',
                    runtime: 'PHP 8.4.1',
                }),
                none,
            ),
        ),
    ).toEqual(['Start: Starts the web server on PHP 8.4']);
});

test('what was typed replaces the detection', () => {
    expect(
        text(
            buildFacts(plan({ packageManager: 'npm', port: 3000 }), {
                install: 'npm ci',
                build: 'npm run site',
                start: 'node server.js',
                port: 8080,
            }),
        ),
    ).toEqual([
        'Build: Runs `npm ci`, then `npm run site`',
        'Start: Runs `node server.js`',
        'Check: Waits for an answer on port `8080` before it goes live',
    ]);
});

test.each([
    ['Node 22.11.0', 'Node 22'],
    ['PHP 8.4.1', 'PHP 8.4'],
    ['Go 1.25', 'Go 1.25'],
    ['Bun', 'Bun'],
])('%s is shown as %s', (runtime, shown) => {
    expect(shortRuntime(runtime)).toBe(shown);
});
