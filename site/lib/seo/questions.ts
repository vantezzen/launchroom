import type { SeoLink } from './types';

/**
 * The questions page (docs/21 §8): questions phrased the way people ask a
 * search engine or an AI assistant, each answered in the first sentence and
 * linked to the page with the details. Facts only from the user docs and the
 * other search pages; answers that name other tools stay factual and fair.
 */

export type Question = { id: string; q: string; a: string[]; links: SeoLink[] };
export type QuestionGroup = { title: string; questions: Question[] };

export const questionGroups: QuestionGroup[] = [
    {
        title: 'Choosing a platform',
        questions: [
            {
                id: 'open-source-vercel-alternative',
                q: 'Is there an open-source Vercel alternative I can host myself?',
                a: [
                    'launchroom is one. It’s an MIT-licensed deploy platform you install on your own server with one command. It builds apps from git without a Dockerfile, gives every pull request a preview with its own address and database, and runs PostgreSQL, MySQL and Redis next to your apps with daily backups to your own S3 storage.',
                    'Vercel’s global edge network and scale to zero have no equivalent on one server. The comparison page lists where Vercel is the better pick.',
                ],
                links: [
                    { href: '/alternatives/vercel', label: 'launchroom and Vercel compared' },
                    { href: '/migrate/vercel', label: 'Move from Vercel' },
                ],
            },
            {
                id: 'instead-of-coolify',
                q: 'What can I use instead of Coolify?',
                a: [
                    'Self-hosted options include launchroom, Dokploy, CapRover and Dokku. launchroom differs in how it controls servers: each server connects out to the dashboard and fetches signed instructions, so the dashboard never logs in over SSH. It also puts a web firewall in front of every public app and gives each pull request a preview with its own database.',
                    'launchroom can import Coolify projects, including database data, and can be installed next to Coolify on the same server while you move.',
                ],
                links: [
                    { href: '/alternatives/coolify', label: 'launchroom and Coolify compared' },
                    { href: '/migrate/coolify', label: 'Move from Coolify' },
                ],
            },
            {
                id: 'self-hosted-heroku-alternative',
                q: 'What is a self-hosted alternative to Heroku?',
                a: [
                    'launchroom works like Heroku on a server you rent: push to deploy, workers, release commands, managed Postgres and Redis, and previews per pull request. It’s free and open source, so you pay only for the server.',
                    'Its importer reads Heroku pipelines with a read-only authorization and recreates apps, config vars, Postgres data and domains. Heroku keeps serving until you switch DNS.',
                ],
                links: [
                    { href: '/alternatives/heroku', label: 'launchroom and Heroku compared' },
                    { href: '/migrate/heroku', label: 'Move from Heroku' },
                ],
            },
            {
                id: 'coolify-dokploy-launchroom',
                q: 'Coolify, Dokploy or launchroom: which one should I use?',
                a: [
                    'All three run apps and databases in Docker on servers you own. Coolify and Dokploy are older and have larger communities and more one-click templates. launchroom is managed like a hosting platform. You get previews with their own database, health-checked deploys with one-click rollback, request analytics, a web firewall and vulnerability checks, without SSH from the dashboard.',
                    'Each comparison page lists where the other tool is the better pick.',
                ],
                links: [
                    { href: '/alternatives/coolify', label: 'Compared with Coolify' },
                    { href: '/alternatives/dokploy', label: 'Compared with Dokploy' },
                    { href: '/alternatives', label: 'All comparisons' },
                ],
            },
        ],
    },
    {
        title: 'Deploying frameworks',
        questions: [
            {
                id: 'nextjs-own-server',
                q: 'How do I run Next.js on my own server?',
                a: [
                    'Install launchroom on a Linux server, connect your repository and press Deploy. launchroom detects Next.js and builds it without a Dockerfile. From Next.js 15.4 it builds the standalone output through its own deployment adapter, without changes to your repository, and keeps server actions working across deploys.',
                    'Image optimisation runs in the Next.js server. With several replicas, ISR and `revalidateTag` need a shared cache handler, which the Next.js page explains.',
                ],
                links: [
                    { href: '/deploy/nextjs', label: 'Deploy Next.js' },
                    { href: '/docs/builds/frameworks/nextjs', label: 'Next.js in the docs' },
                ],
            },
            {
                id: 'laravel-vps',
                q: 'How do I deploy Laravel with queues and the scheduler on a VPS?',
                a: [
                    'launchroom builds Laravel from git without a Dockerfile, generates `APP_KEY`, runs `php artisan migrate --force` before traffic moves and serves the app with FrankenPHP behind HTTPS. Queue workers, Horizon, the scheduler and Reverb run as workers from the same image.',
                    'Add PostgreSQL, MySQL or Redis on the canvas and launchroom sets `DB_CONNECTION`, `DB_HOST` and the other variables.',
                ],
                links: [
                    { href: '/deploy/laravel', label: 'Deploy Laravel' },
                    { href: '/alternatives/laravel-forge', label: 'Compared with Laravel Forge' },
                ],
            },
            {
                id: 'preview-deployments-self-hosted',
                q: 'How do I get preview deployments for pull requests on my own server?',
                a: [
                    'launchroom gives every pull request a full copy of the project: its own environment, address and databases. The preview updates on every push and is removed when the pull request closes. Previews are protected by default, so visitors need a team member’s sign-in or a share link.',
                    'It works with GitHub, GitLab, Gitea and Forgejo.',
                ],
                links: [
                    { href: '/docs/projects/previews', label: 'Previews in the docs' },
                    { href: '/deploy', label: 'Frameworks' },
                ],
            },
            {
                id: 'docker-compose-paas',
                q: 'Do I need to write a Dockerfile to deploy on my server?',
                a: [
                    'No. launchroom detects Next.js, Nuxt, SvelteKit, Astro, Laravel, Symfony, Django, FastAPI, Rails, Phoenix, Spring Boot, .NET, Node servers, static sites and more, and builds them with Railpack and framework presets. When your repository has a Dockerfile, launchroom builds that instead.',
                ],
                links: [
                    { href: '/deploy', label: 'All frameworks' },
                    { href: '/docs/builds/how-builds-work', label: 'How builds work' },
                ],
            },
        ],
    },
    {
        title: 'Moving to your own server',
        questions: [
            {
                id: 'move-off-a-platform',
                q: 'How do I move my apps from Vercel, Railway or Heroku to a VPS?',
                a: [
                    'Install launchroom on the VPS, open New project, choose Another platform and paste a read-only token. launchroom shows a plan of every project and the server it lands on, then creates the apps, copies variables and database data, and deploys. The old platform keeps serving until you switch DNS.',
                    'Importers exist for Heroku, Vercel, Railway, Render, Netlify, Fly.io, Supabase, Coolify, Dokploy, CapRover, Portainer and plain Docker hosts.',
                ],
                links: [
                    { href: '/migrate', label: 'All importers' },
                    { href: '/docs/migrate/import-projects', label: 'Import projects' },
                ],
            },
            {
                id: 'cheapest-hosting',
                q: 'What does it cost to host several apps with Postgres on one server?',
                a: [
                    'The server is the cost. launchroom is free, and a VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps with their databases. The cost calculator compares that with hosting platforms for the apps, workers and databases you enter.',
                ],
                links: [
                    { href: '/cost-calculator', label: 'Cost calculator' },
                    { href: '/docs/getting-started/get-a-server', label: 'Get a server' },
                ],
            },
            {
                id: 'postgres-backups-vps',
                q: 'How do I back up Postgres on a VPS?',
                a: [
                    'launchroom backs up managed databases and volumes every day to S3-compatible storage you connect, such as Backblaze B2, Cloudflare R2 or Hetzner Object Storage. Turn on point-in-time recovery to restore PostgreSQL to any second of the retention window.',
                ],
                links: [
                    { href: '/docs/databases/backups', label: 'Backups' },
                    { href: '/docs/databases/point-in-time-recovery', label: 'Point-in-time recovery' },
                ],
            },
        ],
    },
    {
        title: 'Self-hosting apps',
        questions: [
            {
                id: 'self-host-n8n-supabase',
                q: 'How do I self-host n8n, Supabase or Umami with HTTPS and backups?',
                a: [
                    'Start them from a launchroom template: open New project, choose All templates and pick the app. launchroom creates its services and databases, generates its secrets, gives it an HTTPS address or your own domain, and backs up its data every day once backup storage is connected. It checks for new releases and offers updates with a backup first.',
                ],
                links: [
                    { href: '/self-host', label: 'All templates' },
                    { href: '/self-host/supabase', label: 'Self-host Supabase' },
                    { href: '/self-host/n8n', label: 'Self-host n8n' },
                ],
            },
            {
                id: 'home-server-build',
                q: 'Can I use my computer at home as a build server?',
                a: [
                    'Yes. A machine at home connects out to your VPS and joins a private WireGuard network on its own, so you don’t open ports, set up a tunnel or need a static IP. It can take over the builds or run apps.',
                ],
                links: [{ href: '/docs/servers/home-machines', label: 'Home machines' }],
            },
        ],
    },
    {
        title: 'About launchroom',
        questions: [
            {
                id: 'what-is-launchroom',
                q: 'What is launchroom?',
                a: [
                    'launchroom is a free, open-source deploy platform under the MIT license that you install on your own Linux server. It deploys apps from git, runs PostgreSQL, MySQL, MariaDB, Redis, MongoDB and ClickHouse with backups, gives every pull request a preview, and includes logs, metrics, request analytics, alerts, a web firewall and vulnerability checks. More servers, including machines at home, can join later.',
                    'It is in active development and runs our own production apps, which handled 234 million requests in 30 days on one server for €12 a month.',
                ],
                links: [
                    { href: '/', label: 'Overview' },
                    { href: '/case-study', label: 'Case study' },
                    { href: '/docs/getting-started/install', label: 'Install' },
                ],
            },
            {
                id: 'self-hosted-paas-secure',
                q: 'Is a self-hosted PaaS secure?',
                a: [
                    'It depends on how it reaches your servers. launchroom never logs into your servers: each server fetches signed instructions and checks them against its own rules, which refuse privileged containers and host mounts even when the dashboard asks for them. Every public app sits behind a web firewall with the OWASP Core Rule Set, and every environment has its own network.',
                    'You still keep the operating system up to date.',
                ],
                links: [
                    { href: '/features/security', label: 'Security' },
                    { href: '/docs/teams-and-security/security-model', label: 'Security model' },
                ],
            },
            {
                id: 'ai-agent-deploy',
                q: 'Can an AI coding agent deploy to my own server?',
                a: [
                    'Yes. Your dashboard has an MCP server at `/mcp` for Claude, Cursor, VS Code, Codex and other AI apps. Add the address and sign in from the app. The agent can deploy, follow the rollout, read why a deploy failed, apply the suggested fix and check the logs, with only the permissions you approve for its token.',
                ],
                links: [{ href: '/docs/projects/ai-agents', label: 'AI agents' }],
            },
            {
                id: 'requirements',
                q: 'What do I need to run launchroom?',
                a: [
                    'A Linux server with 2 vCPU, 4 GB of memory and 40 GB of disk to start. 2 GB of memory is the minimum. One command installs launchroom, and the installer can install Docker for you.',
                ],
                links: [
                    { href: '/docs/getting-started/get-a-server', label: 'Get a server' },
                    { href: '/docs/getting-started/install', label: 'Install' },
                ],
            },
        ],
    },
];
