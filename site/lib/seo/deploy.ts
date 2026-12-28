import type { SeoPage } from './types';

/**
 * "Deploy <framework> on your own server" pages (docs/21 §8). Facts come from
 * the framework docs (content/docs/builds/frameworks) and the presets in
 * daemon/internal/build/presets; keep them in step when a preset changes.
 */
export const deployPages: SeoPage[] = [
    {
        slug: 'laravel',
        metaTitle: 'Deploy Laravel on your own server',
        metaDescription:
            'Deploy Laravel apps from git to your own server with launchroom: no Dockerfile, migrations before traffic moves, queue workers, the scheduler and a database.',
        label: 'Laravel',
        title: 'Deploy Laravel on your own server.',
        lead: 'Connect a repository and launchroom builds your Laravel app without a Dockerfile. It generates `APP_KEY`, runs migrations before traffic moves and serves the app with FrankenPHP behind HTTPS. Add a database on the canvas and it’s connected.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Migrations before traffic moves',
                text: '`php artisan migrate --force` runs once per deploy in the new image. If it fails, the old version keeps serving.',
            },
            {
                title: 'Workers and the scheduler',
                text: 'Queue workers, Horizon, the scheduler and Reverb run as workers from the same image.',
            },
            {
                title: 'HTTPS without trustProxies',
                text: '`asset()` and `url()` return https links, and `$request->ip()` is the visitor’s address.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Laravel',
                points: [
                    'Detects Laravel from `artisan` and `laravel/framework` in `composer.json`',
                    'Picks the PHP version from `composer.json` and raises it when `composer.lock` needs a newer one',
                    'Installs the PHP extensions your lock file needs, plus the database drivers for connected databases',
                    'Generates `APP_KEY` per environment and sets `APP_URL` to the app’s address, also in previews',
                    'Caches config, routes and views when the container starts, so secrets never end up in the image',
                    'Health checks use your `/up` route when `bootstrap/app.php` defines one',
                    'Sets `LOG_LEVEL=info` and secure session cookies. Your own variables always win',
                ],
            },
            {
                title: 'Queues, Horizon and the scheduler',
                body: [
                    'Workers run the same image as the app and get its variables. Each stops with 60 seconds to finish its current job, and `pcntl` is installed so jobs can finish on shutdown.',
                ],
                points: [
                    '`php artisan queue:work --tries=3` or `php artisan horizon`',
                    '`php artisan schedule:work` for the scheduler',
                    '`php artisan reverb:start` for websockets',
                ],
            },
            {
                title: 'Databases next to the app',
                body: [
                    'Drop PostgreSQL, MySQL, MariaDB or Redis onto the canvas and draw a line to the app. launchroom sets `DB_CONNECTION`, `DB_HOST` and the other variables, so the SQLite default from `.env.example` doesn’t win. Databases are backed up every day to your own S3 storage.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'SQLite in the container resets on every deploy. Use a managed database, or put the file on a volume',
                    'With several replicas, keep sessions and cache in the database or Redis, and uploads on an S3 disk',
                    'A service with a volume runs one replica',
                    'If your repository has its own Dockerfile, launchroom builds it and keeps the runtime settings',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Laravel app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL or MySQL on the canvas, connect it to the app and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Laravel preset. If your repository has a Dockerfile, launchroom uses it instead.',
            },
            {
                q: 'Does it work with Filament and Livewire?',
                a: 'Yes. Extensions such as `intl` for Filament come from your lock file. When your code stores uploads on a local disk, launchroom offers a volume at `/app/storage/app` to keep them across deploys.',
            },
            {
                q: 'Can I run several replicas?',
                a: 'Yes, for apps without a volume. Deploys roll one replica at a time and health-check each one before it takes traffic.',
            },
            {
                q: 'How does it compare with Laravel Forge or Laravel Cloud?',
                a: 'launchroom runs on your own servers like Forge does, and deploys like a hosting platform: previews per pull request, managed databases with backups, and no server configuration by hand. It’s free and open source.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/laravel', label: 'Laravel in the docs' },
            { href: '/docs/getting-started/first-deploy', label: 'Your first deploy' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
    },
    {
        slug: 'nextjs',
        metaTitle: 'Deploy Next.js on your own server',
        metaDescription:
            'Deploy Next.js from git to your own server with launchroom: standalone builds through a deployment adapter, server actions that survive deploys, and previews.',
        label: 'Next.js',
        title: 'Deploy Next.js on your own server.',
        lead: 'Connect a repository and launchroom builds your Next.js app without a Dockerfile. From Next.js 15.4 it builds the standalone output through its own deployment adapter, without changing your repository, and keeps server actions working across deploys.',
        visual: { kind: 'preview' },
        facts: [
            {
                title: 'A smaller image',
                text: 'The image holds the standalone server and the Node toolchain. In launchroom’s tests it was about a third smaller than with `next start`.',
            },
            {
                title: 'Server actions across deploys',
                text: '`NEXT_SERVER_ACTIONS_ENCRYPTION_KEY` is generated once per service and shared by its environments, also when you promote a build.',
            },
            {
                title: 'Assets from the right version',
                text: 'Each build gets a deployment id, so a browser tab from the previous version keeps loading its own assets.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Next.js',
                points: [
                    "Detects Next.js from `next` in your dependencies. A static export (`output: 'export'`) is served as a static site",
                    'Reads the Next.js version from your lockfile, else from the range in `package.json`',
                    'Sets `HOSTNAME=0.0.0.0` and `NEXT_TELEMETRY_DISABLED=1`',
                    'Uses your `basePath` for the health check when `next.config` sets one',
                    'Next.js reads `X-Forwarded-Proto` and `X-Forwarded-Host` itself, and launchroom’s edge always sets them, so HTTPS needs no setup',
                    'With Auth.js or NextAuth, sets `AUTH_TRUST_HOST=true` and generates `AUTH_SECRET` per environment, so sign-in works on every domain and preview',
                    'Your own variables always win',
                ],
            },
            {
                title: 'The deployment adapter',
                body: [
                    'From Next.js 15.4, launchroom builds with `@vantezzen/launchroom-next-adapter`. It is injected through `NEXT_ADAPTER_PATH`, so your repository and `package.json` stay as they are, and nothing is downloaded from npm at build time.',
                ],
                points: [
                    'Builds the standalone output and starts `node .next/standalone/server.js`',
                    'Sets `deploymentId`, so asset URLs stay consistent across replicas',
                    'Copies `public/` and `.next/static` next to `server.js`, which Next.js leaves out',
                    'Pins `outputFileTracingRoot` in monorepos',
                    'Shows what it found in the build panel: routes, middleware, image optimization and ISR routes',
                    "Next.js 14 to 15.3 get `NEXT_DEPLOYMENT_ID` at build, and the standalone handling when you set `output: 'standalone'`",
                ],
            },
            {
                title: 'ISR, caching and images',
                points: [
                    'With one replica, ISR and `revalidateTag` use the cache in the container',
                    'When you set more than one replica, launchroom adds a small Valkey cache that all replicas share, from Next.js 15.4. A `cacheHandler` in `next.config` is kept',
                    'Image optimization runs in the standalone server. On Next.js 14, add `sharp` to your dependencies; the plan warns when it is missing',
                    'The edge server serves the files under `/_next/static` and keeps those of earlier versions, so open pages keep working after a deploy',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    '`NEXT_PUBLIC_*` variables are baked into the browser bundle at build, so they can’t be secrets',
                    'The first build of a new environment runs with a server actions key Next.js generates itself. The shared key applies from the next build on',
                    'An `adapterPath` in your `next.config` wins over launchroom’s adapter',
                    'Remove the launchroom deployment adapter chip under Settings → Build to build with `next start`',
                    'In a monorepo, pick the app’s folder as the root directory. launchroom builds from the workspace root with a build filtered to the app',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Next.js app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas and connect it to the app, which gets `DATABASE_URL`. Press Deploy. Every push after that deploys, and with previews on, every pull request gets its own copy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Next.js preset. If your repository has a Dockerfile, launchroom builds it instead and leaves out the adapter.',
            },
            {
                q: 'Do I have to change `next.config`?',
                a: "No. From Next.js 15.4 the adapter sets standalone output for you. On Next.js 14 to 15.3, the plan suggests `output: 'standalone'` for a smaller image.",
            },
            {
                q: 'Does ISR work with several replicas?',
                a: 'Yes, from Next.js 15.4. launchroom adds a shared cache when you set more than one replica, so `revalidateTag` on one replica takes effect on all. Older versions need your own cache handler or one replica.',
            },
            {
                q: 'Can I use the adapter outside launchroom?',
                a: 'Yes. `@vantezzen/launchroom-next-adapter` is published on npm under the MIT license and works anywhere you run `node server.js` in a container, from Next.js 15.4.',
            },
            {
                q: 'What changes compared with Vercel?',
                a: 'The Next.js server runs in a container on your server. Hashed files come from your edge server, and there is no worldwide network unless you put one in front. In return you get previews, managed databases and rollbacks on hardware you control.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/nextjs', label: 'Next.js in the docs' },
            { href: '/docs/builds/how-builds-work#the-nextjs-adapter', label: 'The Next.js adapter' },
            { href: '/docs/projects/scaling', label: 'Scaling and replicas' },
        ],
        related: ['nuxt', 'sveltekit', 'astro', 'react-router', 'vite', 'node'],
    },
    {
        slug: 'nuxt',
        metaTitle: 'Deploy Nuxt on your own server',
        metaDescription:
            'Deploy Nuxt apps from git to your own server with launchroom: the Nitro server starts on its own, HTTPS works, and each pull request gets a preview.',
        label: 'Nuxt',
        title: 'Deploy Nuxt on your own server.',
        lead: 'Connect a repository and launchroom builds your Nuxt app without a Dockerfile. It starts the Nitro server, puts the health check under your base URL and serves the app over HTTPS.',
        visual: { kind: 'preview' },
        facts: [
            {
                title: 'Starts the Nitro server',
                text: 'launchroom runs `node .output/server/index.mjs`, the server `nuxt build` produces.',
            },
            {
                title: 'HTTPS without extra setup',
                text: 'Nuxt and its h3 server read `X-Forwarded-Proto` themselves, and launchroom’s edge always sets it.',
            },
            {
                title: 'Health check under your base URL',
                text: 'When `app.baseURL` is set, the health check uses it instead of `/`.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Nuxt',
                points: [
                    'Detects Nuxt from `nuxt` in your dependencies',
                    'Sets `HOST` and `HOSTNAME` to `0.0.0.0` and serves on port 3000',
                    'Picks the Node version from `.nvmrc` or `engines` in `package.json` and shows where it came from in Settings → Build',
                    'With Auth.js, sets `AUTH_TRUST_HOST=true` and generates `AUTH_SECRET` per environment',
                    'Your own variables always win',
                ],
            },
            {
                title: 'Nitro presets',
                body: [
                    'launchroom runs the Node server Nitro builds by default. If `nuxt.config` sets a Nitro preset for another host, such as Vercel or Cloudflare, the build has no Node server, and the plan warns before the first build. Remove the preset or use `node-server`.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'launchroom reads `app.baseURL` from `nuxt.config` as written. A computed value isn’t picked up',
                    'In a monorepo, pick the app’s folder as the root directory. launchroom builds from the workspace root with a build filtered to the app',
                    'Connected databases add `DATABASE_URL` or `REDIS_URL` to the app’s variables',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Nuxt app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas if your app needs one, connect it and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Nuxt preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Which Nitro preset should I use?',
                a: 'The default Node server, or `node-server`. Presets for other hosts build output that launchroom can’t start, and the plan says so.',
            },
            {
                q: 'Can every pull request get a preview?',
                a: 'Yes. Turn on previews in the project’s Settings → Previews. Each pull request gets its own environment, URL and databases, and is removed when the pull request closes.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#nuxt', label: 'Nuxt in the docs' },
            { href: '/docs/projects/previews', label: 'Previews' },
            { href: '/docs/getting-started/first-deploy', label: 'Your first deploy' },
        ],
        related: ['nextjs', 'sveltekit', 'astro', 'vite'],
    },
    {
        slug: 'sveltekit',
        metaTitle: 'Deploy SvelteKit on your own server',
        metaDescription:
            'Deploy SvelteKit from git to your own server with launchroom: adapter-node starts on its own, getClientAddress() returns the visitor’s IP, and HTTPS is set up.',
        label: 'SvelteKit',
        title: 'Deploy SvelteKit on your own server.',
        lead: 'Connect a repository and launchroom builds your SvelteKit app without a Dockerfile. It starts the adapter-node server, passes on the visitor’s IP address and puts the health check under your base path.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Starts adapter-node',
                text: 'With `@sveltejs/adapter-node`, launchroom runs `node build`, or the `out` folder you configured.',
            },
            {
                title: 'The visitor’s IP address',
                text: '`ADDRESS_HEADER=X-Forwarded-For` and `XFF_DEPTH=1`, so `getClientAddress()` returns the visitor’s IP.',
            },
            {
                title: 'adapter-auto works',
                text: 'With `adapter-auto`, Railpack builds with adapter-node.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for SvelteKit',
                points: [
                    'Detects SvelteKit from `@sveltejs/kit` and reads the adapter from `svelte.config`',
                    'Sets `HOST` and `HOSTNAME` to `0.0.0.0` and serves on port 3000',
                    'Uses `kit.paths.base` for the health check',
                    'With Auth.js, sets `AUTH_TRUST_HOST=true` and generates `AUTH_SECRET` per environment',
                    'Your own variables always win',
                ],
            },
            {
                title: 'Adapters',
                body: [
                    'launchroom runs a Node server. The plan warns before the first build when the app uses an adapter that doesn’t build one:',
                ],
                points: [
                    '`adapter-static` builds files without a server. Switch to `@sveltejs/adapter-node`',
                    'Adapters for other hosts, such as Vercel, Netlify or Cloudflare, build output launchroom can’t start. Switch to `@sveltejs/adapter-node`',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    '`PUBLIC_*` variables are baked into the browser bundle at build, so they can’t be secrets',
                    'In a monorepo, pick the app’s folder as the root directory. launchroom builds from the workspace root with a build filtered to the app',
                ],
            },
        ],
        steps: {
            title: 'Deploy a SvelteKit app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas if your app needs one, connect it so the app gets `DATABASE_URL`, and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its SvelteKit preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Do I have to switch from adapter-auto?',
                a: 'No. With `adapter-auto`, Railpack builds with adapter-node. Installing `@sveltejs/adapter-node` yourself works the same way.',
            },
            {
                q: 'Can I deploy a static SvelteKit site?',
                a: 'With `adapter-static` there is no server to start, and the plan warns about it. Use adapter-node to deploy it as a server.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#sveltekit', label: 'SvelteKit in the docs' },
            { href: '/docs/builds/how-builds-work', label: 'How builds work' },
            { href: '/docs/getting-started/first-deploy', label: 'Your first deploy' },
        ],
        related: ['nextjs', 'nuxt', 'astro', 'vite'],
    },
    {
        slug: 'astro',
        metaTitle: 'Deploy Astro on your own server',
        metaDescription:
            'Deploy Astro from git to your own server with launchroom: static sites served with cache headers and real 404 pages, or the @astrojs/node server with HTTPS.',
        label: 'Astro',
        title: 'Deploy Astro on your own server.',
        lead: 'Connect a repository and launchroom builds your Astro site without a Dockerfile. A static site is served with cache headers and real 404 pages. With `@astrojs/node`, launchroom starts the server and makes HTTPS requests look like HTTPS.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Static or server',
                text: 'Without a server adapter, Astro builds to files that Caddy serves. With `@astrojs/node` in standalone mode, launchroom runs the server.',
            },
            {
                title: 'Cache headers for `/_astro/`',
                text: 'Hashed assets are cached for a year. Everything else is revalidated on each visit.',
            },
            {
                title: 'Real 404 pages',
                text: 'Unknown paths get your `404.html` with a 404 status.',
            },
        ],
        sections: [
            {
                title: 'Static Astro sites',
                points: [
                    'Caddy serves the output on port 8080',
                    'Hashed assets under `/_astro/` are cached for a year, other files are revalidated on each visit',
                    'Unknown paths answer with `404.html` and a 404 status instead of the home page',
                    'No Node server runs at runtime',
                ],
            },
            {
                title: 'Astro with @astrojs/node',
                points: [
                    'Starts `node ./dist/server/entry.mjs` on port 3000',
                    'Loads a small module through `NODE_OPTIONS`, so requests that reached launchroom over HTTPS are marked secure. It needs Node 18.18 or later',
                    'Uses `base` for the health check',
                    "The plan warns about middleware mode, where `entry.mjs` is a handler for your own server. Use `mode: 'standalone'`",
                    'The plan warns about adapters for other hosts, such as Vercel, Netlify or Cloudflare',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'A `NODE_OPTIONS` variable you set replaces the HTTPS module',
                    '`PUBLIC_*` variables are baked into the bundle at build, so they can’t be secrets',
                    'In a monorepo, pick the app’s folder as the root directory',
                ],
            },
        ],
        steps: {
            title: 'Deploy an Astro site',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Deploy',
                    body: 'Press Deploy. A server build can connect to a database on the canvas. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Astro handling. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'How does launchroom tell a static site from a server?',
                a: 'An Astro site without a server adapter is served as static files. With `@astrojs/node` in standalone mode, launchroom runs the server.',
            },
            {
                q: 'Does the static site get HTTPS?',
                a: 'Yes. launchroom’s edge serves every app over HTTPS with automatic certificates.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#astro', label: 'Astro in the docs' },
            { href: '/docs/builds/frameworks/javascript#static-sites', label: 'Static sites' },
            { href: '/docs/projects/domains-and-tls', label: 'Domains and TLS' },
        ],
        related: ['nextjs', 'sveltekit', 'gatsby', 'vite'],
    },
    {
        slug: 'react-router',
        metaTitle: 'Deploy React Router and Remix on your own server',
        metaDescription:
            'Deploy React Router 7 and Remix apps from git to your own server with launchroom: your start script runs, HTTPS works, and there’s no Dockerfile.',
        label: 'React Router and Remix',
        title: 'Deploy React Router and Remix on your own server.',
        lead: 'Connect a repository and launchroom builds your React Router 7 or Remix app without a Dockerfile. It keeps your start script, makes HTTPS requests look like HTTPS and puts the health check under your basename.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Your start script',
                text: 'launchroom keeps the `start` script from `package.json`. Without one, it starts `react-router-serve` or `remix-serve` when installed.',
            },
            {
                title: 'HTTPS behind the edge',
                text: 'A small module marks requests that reached launchroom over HTTPS as secure, so cookies and redirects use `https`.',
            },
            {
                title: 'Health check under basename',
                text: 'When the app sets a `basename`, the health check uses it instead of `/`.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up',
                points: [
                    'Detects React Router 7 in framework mode from `@react-router/dev`, and Remix from `@remix-run/dev`',
                    'Without a `start` script, runs `react-router-serve` or `remix-serve` with `./build/server/index.js` when the package is installed, and warns otherwise',
                    'Sets `HOST` and `HOSTNAME` to `0.0.0.0` and serves on port 3000',
                    'Loads the HTTPS module through `NODE_OPTIONS` on Node 18.18 and later',
                    'With Auth.js, sets `AUTH_TRUST_HOST=true` and generates `AUTH_SECRET` per environment',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Add a `start` script or install `@react-router/serve` (or `@remix-run/serve`) if the plan warns about a missing start command',
                    'A `NODE_OPTIONS` variable you set replaces the HTTPS module',
                    'In a monorepo, pick the app’s folder as the root directory. launchroom builds from the workspace root with a build filtered to the app',
                    'Connected databases add `DATABASE_URL` or `REDIS_URL` to the app’s variables',
                ],
            },
        ],
        steps: {
            title: 'Deploy a React Router app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas if your app needs one, connect it and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its React Router preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Does it work with Remix 2?',
                a: 'Yes. Remix apps with `@remix-run/dev` get the same preset as React Router 7 in framework mode.',
            },
            {
                q: 'Can I turn the HTTPS module off?',
                a: 'Yes. Remove its chip under Settings → Build → Preset decisions if your app sets up proxy trust itself.',
            },
        ],
        docs: [
            {
                href: '/docs/builds/frameworks/javascript#react-router-and-remix',
                label: 'React Router and Remix in the docs',
            },
            { href: '/docs/builds/how-builds-work', label: 'How builds work' },
        ],
        related: ['nextjs', 'tanstack-start', 'vite', 'node'],
    },
    {
        slug: 'tanstack-start',
        metaTitle: 'Deploy TanStack Start on your own server',
        metaDescription:
            'Deploy TanStack Start apps from git to your own server with launchroom: the detected start command runs and HTTPS works, without a Dockerfile.',
        label: 'TanStack Start',
        title: 'Deploy TanStack Start on your own server.',
        lead: 'Connect a repository and launchroom builds your TanStack Start app without a Dockerfile. It keeps the start command Railpack detects and makes requests that came in over HTTPS look like HTTPS.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'React and Solid',
                text: 'Detected from `@tanstack/react-start`, `@tanstack/solid-start` or `@tanstack/start`.',
            },
            {
                title: 'HTTPS behind the edge',
                text: 'A small module marks requests that reached launchroom over HTTPS as secure, so cookies and redirects use `https`.',
            },
            {
                title: 'Rolling deploys',
                text: 'New replicas are health-checked before traffic moves. If they fail, the old version keeps serving.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up',
                points: [
                    'Keeps the start command Railpack detects',
                    'Sets `HOST` and `HOSTNAME` to `0.0.0.0` and serves on port 3000',
                    'Loads the HTTPS module through `NODE_OPTIONS` on Node 18.18 and later',
                    'With Auth.js, sets `AUTH_TRUST_HOST=true` and generates `AUTH_SECRET` per environment',
                    'Your own variables always win',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'A `NODE_OPTIONS` variable you set replaces the HTTPS module',
                    'In a monorepo, pick the app’s folder as the root directory. launchroom builds from the workspace root with a build filtered to the app',
                    'For 10 minutes after a production deploy, launchroom watches the app and rolls back once if it keeps crashing',
                ],
            },
        ],
        steps: {
            title: 'Deploy a TanStack Start app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas if your app needs one, connect it so the app gets `DATABASE_URL`, and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds the app and launchroom adds its TanStack Start settings. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Which start command runs?',
                a: 'The one Railpack detects for your app. You can override it in Settings → Deploy.',
            },
            {
                q: 'Can I roll back a deploy?',
                a: 'Yes. A rollback points the service at an earlier image, without a rebuild, and takes seconds.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#tanstack-start', label: 'TanStack Start in the docs' },
            { href: '/docs/builds/how-builds-work#rollback', label: 'Rollback' },
        ],
        related: ['react-router', 'nextjs', 'vite', 'node'],
    },
    {
        slug: 'angular',
        metaTitle: 'Deploy Angular on your own server',
        metaDescription:
            'Deploy Angular from git to your own server with launchroom: server rendering with @angular/ssr, or a single-page app served with cache headers. No Dockerfile.',
        label: 'Angular',
        title: 'Deploy Angular on your own server.',
        lead: 'Connect a repository and launchroom builds your Angular app without a Dockerfile. With `@angular/ssr` it starts the server build. Without it, the app is served as static files with cache headers.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Server rendering',
                text: 'When `angular.json` builds with `@angular/ssr`, launchroom starts `node <output>/server/server.mjs`.',
            },
            {
                title: 'Single-page apps',
                text: 'Without server rendering, Caddy serves the build and falls back to `index.html`.',
            },
            {
                title: 'HTTPS behind the edge',
                text: 'The server build marks requests that reached launchroom over HTTPS as secure.',
            },
        ],
        sections: [
            {
                title: 'Angular with server rendering',
                points: [
                    'Detected from `@angular/ssr` and a server build in `angular.json`',
                    'Builds a server instead of a static site and starts `node <output>/server/server.mjs`',
                    'Loads the HTTPS module through `NODE_OPTIONS` on Node 18.18 and later',
                    'Sets `HOST` and `HOSTNAME` to `0.0.0.0`',
                ],
            },
            {
                title: 'Angular as a single-page app',
                points: [
                    'Caddy serves the build output on port 8080',
                    'Hashed assets are cached for a year, everything else is revalidated on each visit',
                    'Unknown paths fall back to `index.html`, so client-side routes work',
                    'No Node server runs at runtime',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Set `RAILPACK_SPA_OUTPUT_DIR` as a build variable to change the output folder',
                    'In a monorepo, pick the app’s folder as the root directory',
                ],
            },
        ],
        steps: {
            title: 'Deploy an Angular app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Deploy',
                    body: 'Press Deploy. Every push after that deploys, and each one is health-checked before traffic moves.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Angular handling. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'How does launchroom decide between server and static?',
                a: 'It looks for `@angular/ssr` and a server build in `angular.json`. With both, it runs the server. Otherwise it serves the build as a single-page app.',
            },
            {
                q: 'Does the single-page app get HTTPS?',
                a: 'Yes. launchroom’s edge serves every app over HTTPS with automatic certificates.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#angular-with-server-rendering', label: 'Angular in the docs' },
            { href: '/docs/builds/frameworks/javascript#static-sites', label: 'Static sites' },
        ],
        related: ['vite', 'nextjs', 'node'],
    },
    {
        slug: 'gatsby',
        metaTitle: 'Deploy Gatsby on your own server',
        metaDescription:
            'Deploy Gatsby sites from git to your own server with launchroom: the production build is served with gatsby serve, not the dev server, and HTTPS is set up.',
        label: 'Gatsby',
        title: 'Deploy Gatsby on your own server.',
        lead: 'Connect a repository and launchroom builds your Gatsby site without a Dockerfile. It serves the production build with `gatsby serve` on the service’s port.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Production build',
                text: 'A Gatsby starter’s `start` script runs the development server. launchroom replaces it with `gatsby serve`.',
            },
            {
                title: 'Listens on all interfaces',
                text: '`gatsby serve --host 0.0.0.0` on the service’s port, 3000 by default.',
            },
            {
                title: 'HTTPS',
                text: 'launchroom’s edge serves the site over HTTPS with automatic certificates.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Gatsby',
                points: [
                    'Detects Gatsby from `gatsby` in your dependencies',
                    'Starts `gatsby serve --host 0.0.0.0 --port $PORT` instead of `gatsby develop`',
                    'Picks the Node version from `.nvmrc` or `engines` in `package.json` and shows where it came from in Settings → Build',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    '`GATSBY_*` variables are baked into the bundle at build, so they can’t be secrets',
                    'When Gatsby output is served as static files, unknown paths answer with `404.html` and a 404 status',
                    'In a monorepo, pick the site’s folder as the root directory',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Gatsby site',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Deploy',
                    body: 'Press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Gatsby preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Why doesn’t launchroom use my start script?',
                a: 'In a Gatsby starter, `start` runs `gatsby develop`, the development server. launchroom serves the production build instead. You can remove the chip under Settings → Build → Preset decisions.',
            },
            {
                q: 'Can each pull request get a preview?',
                a: 'Yes. Turn on previews in the project’s Settings → Previews.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#gatsby', label: 'Gatsby in the docs' },
            { href: '/docs/projects/previews', label: 'Previews' },
        ],
        related: ['astro', 'vite', 'nextjs'],
    },
    {
        slug: 'vite',
        metaTitle: 'Deploy a Vite or React app on your own server',
        metaDescription:
            'Deploy Vite, React and Create React App single-page apps from git to your own server with launchroom: cache headers, index.html fallback and HTTPS.',
        label: 'Vite and static sites',
        title: 'Deploy a Vite or React app on your own server.',
        lead: 'Connect a repository and launchroom builds your single-page app and serves the files from your edge server, without a container. Hashed assets get long cache headers, client-side routes fall back to `index.html`, and no Node server runs at runtime.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Cache headers',
                text: 'Hashed assets under `/assets/` and `/static/js/` are cached for a year. Everything else is revalidated on each visit.',
            },
            {
                title: 'Client-side routing',
                text: 'Single-page apps fall back to `index.html` for unknown paths.',
            },
            {
                title: 'Vite `base`',
                text: 'A `base` such as `/app/` is served under that path.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up',
                points: [
                    'Detects single-page apps from Vite, Create React App, Angular without server rendering, static Astro and Next.js exports',
                    'Builds with Railpack, then copies the output folder to your edge servers, which serve it without a container',
                    'Hashed assets under `/assets/`, `/_astro/`, `/_next/static/` and `/static/js|css|media/` are cached for a year',
                    'Multi-page output answers unknown paths with its `404.html` and a 404 status',
                    'Settings show the SPA fallback and the output folder',
                ],
            },
            {
                title: 'Build variables',
                body: [
                    '`VITE_*` and `REACT_APP_*` variables are baked into the browser bundle at build. Anyone can read them, so keep secrets out of them. Set them as build variables in the variable editor.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Set `RAILPACK_SPA_OUTPUT_DIR` as a build variable to change the output folder, or `RAILPACK_NO_SPA=1` to turn the static handling off',
                    'Pick the Static files builder in Settings → Build to force static serving',
                    'With your own `Caddyfile` in the repository, or in a workspace build, the site runs in a container instead',
                    'Functions in `api/`, `netlify/functions` or `supabase/functions` don’t run on a static site. Add them to the project as a small server',
                ],
            },
        ],
        steps: {
            title: 'Deploy a single-page app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Deploy',
                    body: 'Add your `VITE_*` build variables and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile or an nginx config?',
                a: 'No. launchroom builds the app with Railpack and your edge server serves it, including cache headers and the `index.html` fallback.',
            },
            {
                q: 'Can I host the API next to it?',
                a: 'Yes. Add the API as another app on the same project’s canvas, from the same repository or another one. A path rule on the domain can send `/api` to it.',
            },
            {
                q: 'Do serverless functions in the repository run?',
                a: 'No. A static site has no server, and a request to `/api/…` gets `index.html`. Move the functions into a small server and add it as an app.',
            },
            {
                q: 'Does the site get HTTPS?',
                a: 'Yes. launchroom’s edge serves every app over HTTPS with automatic certificates.',
            },
        ],
        docs: [
            { href: '/docs/builds/static-sites', label: 'Static sites in the docs' },
            { href: '/docs/builds/how-builds-work#build-time-and-runtime-variables', label: 'Build-time variables' },
        ],
        related: ['astro', 'angular', 'nextjs', 'node'],
    },
    {
        slug: 'node',
        metaTitle: 'Deploy Express, Fastify and NestJS on your own server',
        metaDescription:
            'Deploy Node.js servers built with Express, Fastify, Hono, Koa or NestJS from git to your own server with launchroom: PORT, HTTPS and the compiled Nest app.',
        label: 'Node.js',
        title: 'Deploy Express, Fastify and NestJS on your own server.',
        lead: 'Connect a repository and launchroom builds your Node.js server without a Dockerfile. It sets `PORT`, makes requests that came in over HTTPS look like HTTPS, and starts the compiled app for NestJS.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: '`req.secure` works',
                text: 'A small module marks requests that reached launchroom over HTTPS as secure, so cookies and redirects use `https`.',
            },
            {
                title: 'NestJS starts compiled',
                text: 'launchroom runs `start:prod` instead of `nest start`, which compiles at every start.',
            },
            {
                title: 'Port checks',
                text: 'launchroom sets `PORT=3000` and warns when your code calls `listen(3000)` without reading it.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up',
                points: [
                    'Recognises Express, Fastify, Hono, Koa and NestJS from your dependencies, and builds any other app with a `package.json`',
                    'Sets `PORT=3000` and `HOST` and `HOSTNAME` to `0.0.0.0`',
                    'Loads the HTTPS module through `NODE_OPTIONS` on Node 18.18 and later',
                    'Warns when `package.json` has no `start` script or `main`',
                    'With Auth.js, sets `AUTH_TRUST_HOST=true` and generates `AUTH_SECRET` per environment',
                    'Picks the Node version from `.nvmrc` or `engines` in `package.json`',
                ],
            },
            {
                title: 'Monorepos',
                body: [
                    'When the app sits inside a pnpm, yarn, npm or Bun workspace, launchroom builds from the workspace root with a build filtered to the app and its dependencies. Turborepo and Nx are detected too. Pick the app’s folder as the root directory.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Read `process.env.PORT` in your server',
                    'A `NODE_OPTIONS` variable you set replaces the HTTPS module',
                    'Connected databases add `DATABASE_URL` or `REDIS_URL`, which Prisma and most libraries read',
                    'Add a worker on the canvas to run a queue consumer from the app’s image with its own start command',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Node.js server',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL or Redis on the canvas, connect it to the app and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Node server preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'My server listens on a fixed port. Does that work?',
                a: 'When a service has no port set and the app listens on exactly one port, launchroom sets that port and deploys again. Reading `process.env.PORT` avoids the extra deploy.',
            },
            {
                q: 'Does it work with TypeScript?',
                a: 'Yes, as long as your `build` script compiles it and `start` runs the output. For NestJS, launchroom starts `start:prod`.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/javascript#node-servers', label: 'Node servers in the docs' },
            { href: '/docs/builds/how-builds-work#monorepos', label: 'Monorepos' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
        related: ['nextjs', 'bun', 'deno', 'react-router'],
    },
    {
        slug: 'symfony',
        metaTitle: 'Deploy Symfony on your own server',
        metaDescription:
            'Deploy Symfony apps from git to your own server with launchroom: Doctrine migrations before traffic moves, a generated APP_SECRET, proxy trust and a database.',
        label: 'Symfony',
        title: 'Deploy Symfony on your own server.',
        lead: 'Connect a repository and launchroom builds your Symfony app without a Dockerfile. It runs Doctrine migrations before traffic moves, generates `APP_SECRET` and serves the app with FrankenPHP behind HTTPS.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Migrations before traffic moves',
                text: 'With the Doctrine migrations bundle, migrations run once per deploy in the new image. If they fail, the old version keeps serving.',
            },
            {
                title: 'Proxy trust',
                text: '`SYMFONY_TRUSTED_PROXIES` and `TRUSTED_PROXIES` name launchroom’s proxy, so Symfony knows the request was HTTPS.',
            },
            {
                title: 'URLs outside requests',
                text: '`DEFAULT_URI` follows the environment’s domain, for commands, Messenger and mail.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Symfony',
                points: [
                    'Detects Symfony from `symfony/framework-bundle`, or from `bin/console` and `symfony.lock`',
                    'Runs `php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration` as the release command',
                    'Generates `APP_SECRET` per environment and keeps it across deploys',
                    'Sets `REMOTE_ADDR` to the visitor’s IP address',
                    'Serves the app with FrankenPHP on port 8080, with logs at info level',
                    'Your own `APP_SECRET`, `DEFAULT_URI` or `TRUSTED_PROXIES` always wins',
                ],
            },
            {
                title: 'PHP version and extensions',
                body: [
                    'launchroom picks the PHP version from `composer.json` and raises it when `composer.lock` needs a newer one. It adds the extensions your lock file needs and the drivers for connected databases, such as `pdo_pgsql` for PostgreSQL. Your repository stays as it is.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    "If your Symfony version doesn’t read `SYMFONY_TRUSTED_PROXIES`, set `trusted_proxies: '%env(TRUSTED_PROXIES)%'` in `config/packages/framework.yaml`",
                    'With your own `Caddyfile` in the repository, launchroom leaves it as it is',
                    'With your own Dockerfile, install the extensions and set up proxy trust there',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Symfony app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL or MySQL on the canvas, connect it so the app gets `DATABASE_URL`, and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Symfony preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'What if migrations fail?',
                a: 'Nothing rolls out and the current version keeps serving. The deployment shows the release command’s log.',
            },
            {
                q: 'Why does my app say "could not find driver"?',
                a: 'An app without the database driver in `composer.json` fails that way. launchroom adds the driver for every database you connect, so connect the database on the canvas and deploy again.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/php#symfony', label: 'Symfony in the docs' },
            { href: '/docs/builds/how-builds-work#php-database-drivers', label: 'PHP database drivers' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
        related: ['laravel', 'php', 'django', 'rails'],
    },
    {
        slug: 'php',
        metaTitle: 'Deploy a PHP app on your own server',
        metaDescription:
            'Deploy PHP apps from git to your own server with launchroom: FrankenPHP behind HTTPS, the visitor’s IP in REMOTE_ADDR, and database drivers added for you.',
        label: 'PHP',
        title: 'Deploy a PHP app on your own server.',
        lead: 'Connect a repository and launchroom builds your PHP app without a Dockerfile. FrankenPHP serves it behind HTTPS, `REMOTE_ADDR` is the visitor’s address, and the drivers for your databases are added to the build.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Only `public/` is served',
                text: 'When `public/index.php` exists and the root has none, `vendor/` and your config stay private.',
            },
            {
                title: 'HTTPS in PHP',
                text: "`$_SERVER['HTTPS']` is `on` for requests that came in over HTTPS, so redirects use `https://`.",
            },
            {
                title: 'Database drivers',
                text: 'Connecting PostgreSQL adds `pdo_pgsql` to the build, MySQL adds `pdo_mysql`, Redis adds `redis`.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for PHP',
                points: [
                    'Applies to PHP apps without a framework preset, such as Slim or custom code',
                    'Serves the app with FrankenPHP on port 8080',
                    'Sets `REMOTE_ADDR` to the visitor’s IP address, so rate limits and logs see the real client',
                    'Picks the PHP version from `composer.json` and raises it when `composer.lock` needs a newer one',
                    'Adds the extensions your lock file needs',
                    'Logs at info level instead of a debug line for every request',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'With your own `Caddyfile` in the repository, launchroom leaves it as it is. The docs list the lines to add',
                    'With your own Dockerfile, install the extensions there. launchroom warns about the ones it would add',
                    'Connecting a new database rebuilds the app so the driver is in the image',
                ],
            },
        ],
        steps: {
            title: 'Deploy a PHP app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add MySQL, MariaDB or PostgreSQL on the canvas, connect it to the app and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds PHP apps with FrankenPHP, and launchroom adjusts the server for HTTPS and the visitor’s IP. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Why does my app say "could not find driver"?',
                a: 'An app without the database driver in `composer.json` fails that way. launchroom adds the driver for every database you connect, so connect the database on the canvas and deploy again.',
            },
            {
                q: 'Is there a guide for Laravel or Symfony?',
                a: 'Yes. Both have their own presets with migrations and generated secrets.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/php#plain-php', label: 'PHP in the docs' },
            {
                href: '/docs/builds/how-builds-work#https-visitor-ip-and-logs-for-php-apps',
                label: 'HTTPS and visitor IP for PHP',
            },
        ],
        related: ['laravel', 'symfony'],
    },
    {
        slug: 'django',
        metaTitle: 'Deploy Django on your own server',
        metaDescription:
            'Deploy Django from git to your own server with launchroom: migrations before traffic moves, ALLOWED_HOSTS and CSRF origins per domain, static files and Celery.',
        label: 'Django',
        title: 'Deploy Django on your own server.',
        lead: 'Connect a repository and launchroom builds your Django app without a Dockerfile. It runs migrations before traffic moves, adds each environment’s domains to `ALLOWED_HOSTS` and `CSRF_TRUSTED_ORIGINS`, and starts gunicorn behind HTTPS.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Migrations before traffic moves',
                text: '`python manage.py migrate --noinput` runs once per deploy in the new image. If it fails, the old version keeps serving.',
            },
            {
                title: 'Allowed hosts per environment',
                text: 'Production, staging and every preview get their own domains in `ALLOWED_HOSTS` and `CSRF_TRUSTED_ORIGINS`.',
            },
            {
                title: 'Static files',
                text: '`collectstatic` runs at build when `STATIC_ROOT` is set, and WhiteNoise is added to `MIDDLEWARE` when installed.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Django',
                points: [
                    'Detects Django from `manage.py` and `django` in your dependencies',
                    'Starts gunicorn on `WSGI_APPLICATION`, or uvicorn or daphne for an ASGI app with Channels, Daphne or uvicorn installed',
                    'Installs gunicorn when your dependencies don’t list it',
                    'Generates `SECRET_KEY` per environment when your settings read it from a variable',
                    'Sets `FORWARDED_ALLOW_IPS`, so gunicorn and uvicorn know the request was HTTPS and who sent it',
                    'Sets `WEB_CONCURRENCY` from the service’s CPU and memory',
                    'The health check asks for the service’s domain, so Django answers it like a visitor’s request',
                ],
            },
            {
                title: 'ALLOWED_HOSTS and CSRF origins',
                points: [
                    'Settings that read them from variables get those variables set to the environment’s domains',
                    'With a fixed `ALLOWED_HOSTS`, launchroom loads your settings unchanged through a small settings module and appends the domains. It also sets `SECURE_PROXY_SSL_HEADER` if you haven’t',
                    'With `ALLOWED_HOSTS = ["*"]`, there is nothing to do',
                ],
            },
            {
                title: 'Celery and databases',
                body: [
                    'When Celery is installed, launchroom suggests a worker and a beat process from the same image. The worker gets 60 seconds to finish running tasks when it stops. Connect PostgreSQL or Redis on the canvas and the app gets `DATABASE_URL` or `REDIS_URL`. Databases are backed up every day to your own S3 storage.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'SQLite in the container resets on every deploy. Connect a database, or keep the file on a volume',
                    'A service with a volume runs one replica',
                    'A `DJANGO_SETTINGS_MODULE` variable you set turns the settings module off',
                    'With your own Dockerfile, the settings module and the release command are left out',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Django app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas, connect it so the app gets `DATABASE_URL`, and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Django preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Does launchroom change my settings.py?',
                a: 'No. When `ALLOWED_HOSTS` is fixed, a small settings module loads your settings unchanged and appends the domains. Your code stays as it is.',
            },
            {
                q: 'Does it work with Django Channels?',
                a: 'Yes. With Channels, Daphne or uvicorn installed, launchroom starts the ASGI app instead of gunicorn.',
            },
            {
                q: 'Why do my static files return 404?',
                a: 'Django doesn’t serve static files in production. Set `STATIC_ROOT` and add `whitenoise` to your dependencies, and launchroom adds its middleware. The plan warns until then.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/django', label: 'Django in the docs' },
            { href: '/docs/projects/variables', label: 'Variables' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
        related: ['fastapi', 'flask', 'rails', 'laravel'],
    },
    {
        slug: 'fastapi',
        metaTitle: 'Deploy FastAPI on your own server',
        metaDescription:
            'Deploy FastAPI from git to your own server with launchroom: the app object is found, it starts with fastapi run or uvicorn, and HTTPS works.',
        label: 'FastAPI',
        title: 'Deploy FastAPI on your own server.',
        lead: 'Connect a repository and launchroom builds your FastAPI app without a Dockerfile. It finds the app object, starts it with `fastapi run` or uvicorn, and makes `request.url` start with `https://`.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Finds your app',
                text: 'launchroom looks for the app object in `main.py`, `app.py`, `app/main.py` or `src/*/main.py`.',
            },
            {
                title: 'HTTPS behind the edge',
                text: '`FORWARDED_ALLOW_IPS` names launchroom’s proxy, so uvicorn takes the scheme and client address from it.',
            },
            {
                title: 'APIs without a home page',
                text: 'The health check uses `/`, where any answer below 500 counts.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for FastAPI',
                points: [
                    'Detects FastAPI from `fastapi` in your dependencies',
                    'Starts `fastapi run` with `fastapi[standard]` installed, else uvicorn with `<module>:<app>`',
                    'Serves on port 8000',
                    'Sets `WEB_CONCURRENCY` from the service’s CPU and memory: two per CPU, at most one per 256 MB',
                    'Warns when it can’t find the app object, or when uvicorn is missing',
                ],
            },
            {
                title: 'Workers and databases',
                body: [
                    'Connect PostgreSQL or Redis on the canvas and the app gets `DATABASE_URL` or `REDIS_URL`. For background jobs, add a worker: it runs the app’s image with its own start command.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Add `uvicorn` or `fastapi[standard]` to your dependencies when the plan says it is missing',
                    'Set your own `WEB_CONCURRENCY` to change the worker count',
                    'Set a start command in Settings → Deploy if your app object lives somewhere else',
                ],
            },
        ],
        steps: {
            title: 'Deploy a FastAPI app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas, connect it so the app gets `DATABASE_URL`, and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Python web preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Does it work with Litestar?',
                a: 'Yes. Litestar apps get the same preset and start with uvicorn.',
            },
            {
                q: 'How do I run migrations?',
                a: 'Set a release command in Settings → Deploy, for example `alembic upgrade head`. It runs once per deploy in the new image, before traffic moves.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/django#fastapi-flask-and-litestar', label: 'FastAPI in the docs' },
            { href: '/docs/builds/how-builds-work#the-deployment-steps', label: 'Deployment steps' },
        ],
        related: ['flask', 'django', 'node'],
    },
    {
        slug: 'flask',
        metaTitle: 'Deploy Flask on your own server',
        metaDescription:
            'Deploy Flask from git to your own server with launchroom: the app object is found for you, gunicorn is installed and started, and HTTPS works behind the edge.',
        label: 'Flask',
        title: 'Deploy Flask on your own server.',
        lead: 'Connect a repository and launchroom builds your Flask app without a Dockerfile. It finds the app object and starts it with gunicorn, installing gunicorn when your dependencies don’t list it.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'gunicorn included',
                text: 'launchroom installs a pinned gunicorn when your dependencies don’t list one.',
            },
            {
                title: 'Finds your app',
                text: 'launchroom looks for the app object in `main.py`, `app.py`, `app/main.py` or `src/*/main.py`.',
            },
            {
                title: 'HTTPS behind the edge',
                text: '`FORWARDED_ALLOW_IPS` names launchroom’s proxy, so gunicorn takes the scheme and client address from it.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Flask',
                points: [
                    'Detects Flask from `flask` in your dependencies',
                    'Starts `gunicorn --bind 0.0.0.0:$PORT <module>:<app>` on port 8000',
                    'Sets `WEB_CONCURRENCY` from the service’s CPU and memory, which gunicorn reads',
                    'The health check uses `/`, where any answer below 500 counts',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Add `gunicorn` to your dependencies to choose its version',
                    'Set your own `WEB_CONCURRENCY` to change the worker count',
                    'Connect a database on the canvas and read `DATABASE_URL` in your config',
                    'Set a release command in Settings → Deploy to run migrations once per deploy',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Flask app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas, connect it so the app gets `DATABASE_URL`, and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. launchroom plans the build with Railpack and its Python web preset. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Do I have to add gunicorn?',
                a: 'No. launchroom installs a pinned version when your dependencies don’t list it. Add it yourself to pick the version.',
            },
            {
                q: 'What if launchroom can’t find my app?',
                a: 'The plan warns when there is no app object in the usual files. Set the start command in Settings → Deploy.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/django#fastapi-flask-and-litestar', label: 'Flask in the docs' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
        related: ['fastapi', 'django', 'rails'],
    },
    {
        slug: 'rails',
        metaTitle: 'Deploy Rails on your own server',
        metaDescription:
            'Deploy Ruby on Rails from git to your own server with launchroom: db:prepare before traffic moves, SECRET_KEY_BASE, RAILS_MASTER_KEY, Sidekiq or Solid Queue.',
        label: 'Rails',
        title: 'Deploy Rails on your own server.',
        lead: 'Connect a repository and launchroom builds your Rails app, from the `Dockerfile` Rails generates or with Railpack. It prepares the database before traffic moves, generates `SECRET_KEY_BASE` and asks for `RAILS_MASTER_KEY` when your app needs it.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Rails’ own Dockerfile',
                text: 'Rails 7.1 and later generate a production `Dockerfile`, which launchroom builds by default.',
            },
            {
                title: 'Database before traffic moves',
                text: '`bin/rails db:prepare` creates the database the first time and runs pending migrations after that.',
            },
            {
                title: 'Background jobs',
                text: 'Sidekiq, GoodJob or Solid Queue run as a worker next to the app.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Rails',
                points: [
                    'Sets `RAILS_ENV` and `RACK_ENV` to `production`, logs to stdout, and lets Rails serve static files',
                    'Generates `SECRET_KEY_BASE` per environment and keeps it across deploys',
                    'Runs `bin/rails db:prepare` as the release command on Railpack builds. The Rails Dockerfile’s entrypoint does this itself',
                    'Starts Puma on the service’s port and removes a leftover `server.pid`',
                    'Uses `/up` for the health check when `config/routes.rb` has `rails/health#show`',
                    'With the Rails Dockerfile, listens on port 80 when Thruster is installed, else 3000',
                ],
            },
            {
                title: 'RAILS_MASTER_KEY',
                body: [
                    'launchroom can’t generate the key that decrypts `config/credentials.yml.enc`. When the key isn’t in the repository, the import asks you to paste the contents of `config/master.key`. A deployment without it stops after the build and names the variable.',
                ],
            },
            {
                title: 'Background jobs',
                points: [
                    '`bundle exec sidekiq` for Sidekiq',
                    '`bundle exec good_job start` for GoodJob',
                    '`bin/jobs` for Solid Queue. With SQLite, Solid Queue runs inside Puma instead',
                    'Workers get 30 seconds to finish running jobs when they stop',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'SQLite in production needs the `storage/` volume, or connect a database and read `DATABASE_URL`',
                    'A service with a volume runs one replica',
                    'If your app sets `config.hosts`, add the environment’s domains, for example from the `DOMAINS` variable',
                    'On Railpack builds, `WEB_CONCURRENCY` follows the service’s CPU and memory',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Rails app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. Paste `RAILS_MASTER_KEY` when the import asks for it.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas, connect it so the app gets `DATABASE_URL`, and press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Without one, Railpack builds the app. With the Dockerfile Rails generates, launchroom builds that and still applies the variables, secrets and health check.',
            },
            {
                q: 'Does it work with Rails 8 and Solid Queue?',
                a: 'Yes. launchroom suggests a Solid Queue worker with `bin/jobs`, or runs it inside Puma when the app uses SQLite.',
            },
            {
                q: 'Do I need Kamal?',
                a: 'No. launchroom builds and deploys the app from git, with health-checked rollouts and rollbacks, without a deploy config in your repository.',
            },
            {
                q: 'What happens if Rails blocks a domain?',
                a: 'The deployment and the service panel name the domain. Add it to `config.hosts`.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/rails', label: 'Rails in the docs' },
            { href: '/docs/builds/frameworks/dockerfiles', label: 'Dockerfiles' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
        related: ['django', 'laravel', 'phoenix'],
    },
    {
        slug: 'phoenix',
        metaTitle: 'Deploy Phoenix on your own server',
        metaDescription:
            'Deploy Phoenix and LiveView apps from git to your own server with launchroom: PHX_HOST per domain, a generated SECRET_KEY_BASE and migrations on every deploy.',
        label: 'Phoenix',
        title: 'Deploy Phoenix on your own server.',
        lead: 'Connect a repository and launchroom builds your Phoenix release without a Dockerfile. It sets `PHX_SERVER` and `PHX_HOST`, generates `SECRET_KEY_BASE` and runs your release module’s migrations before traffic moves.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'PHX_HOST follows the domain',
                text: 'Generated URLs and LiveView’s origin check use each environment’s domain, also in previews.',
            },
            {
                title: 'Migrations on every deploy',
                text: 'With Ecto and a release module, `bin/<app> eval <Module>.Release.migrate` runs as the release command.',
            },
            {
                title: 'SECRET_KEY_BASE',
                text: 'Generated per environment as a secret variable and kept across deploys.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for Phoenix',
                points: [
                    'Sets `PHX_SERVER=true`, so the release serves HTTP when it starts',
                    'Sets `PHX_HOST` to each environment’s domain',
                    'Generates `SECRET_KEY_BASE` when the service has none',
                    'Runs the release module’s `migrate` function once per deploy, before traffic moves',
                    'The health check uses `/`, where any answer below 500 counts',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Without a release module, migrations don’t run on deploy, and the plan says so. Run `mix phx.gen.release` and commit `lib/<app>/release.ex`',
                    '`PHX_HOST` is the primary domain. List other domains in `check_origin` in your endpoint config, or LiveView refuses their sockets',
                    'Read `DATABASE_URL` in `config/runtime.exs`, as the generator does',
                    'With your own Dockerfile, the variables and secrets still apply',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Phoenix app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas, connect it so the app gets `DATABASE_URL`, and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds the Elixir release and launchroom adds the Phoenix settings. If your repository has a Dockerfile, launchroom builds it and keeps the variables.',
            },
            {
                q: 'Does LiveView work on custom domains?',
                a: 'On the primary domain, yes. For more domains, add them to `check_origin`. When a socket is refused, the service panel says so.',
            },
            {
                q: 'Can I run several replicas?',
                a: 'Yes, for apps without a volume. Deploys roll one replica at a time and health-check each one before it takes traffic.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/phoenix', label: 'Phoenix in the docs' },
            { href: '/docs/projects/variables', label: 'Variables' },
        ],
        related: ['rails', 'django', 'laravel'],
    },
    {
        slug: 'spring-boot',
        metaTitle: 'Deploy Spring Boot on your own server',
        metaDescription:
            'Deploy Spring Boot and Java apps from git to your own server with launchroom: a heap sized to the memory limit, forwarded headers and Actuator health checks.',
        label: 'Spring Boot',
        title: 'Deploy Spring Boot on your own server.',
        lead: 'Connect a repository and launchroom builds your Maven or Gradle app without a Dockerfile. It sizes the JVM heap to the service’s memory, trusts launchroom’s proxy and uses Actuator for the health check.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Heap sized to the limit',
                text: 'The JVM uses up to 75 % of the service’s memory instead of 25 %, and exits on an out-of-memory error so the container restarts.',
            },
            {
                title: 'HTTPS links',
                text: '`SERVER_FORWARD_HEADERS_STRATEGY=native`, so redirects and generated links use `https` and your domain.',
            },
            {
                title: 'Actuator health',
                text: 'With Spring Boot Actuator, the health check uses its endpoint, including your context path.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up',
                points: [
                    'Every Java app built with Maven or Gradle gets `JAVA_TOOL_OPTIONS=-XX:MaxRAMPercentage=75 -XX:+ExitOnOutOfMemoryError`',
                    'Spring Boot apps get `SERVER_FORWARD_HEADERS_STRATEGY=native`',
                    'With Actuator, the health check uses `/actuator/health`, including `server.servlet.context-path` and the Actuator base path',
                    'The JDK version comes from your project and is shown in Settings → Build',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Spring Boot usually needs 768 MB of memory or more. Set it under Settings → Scaling',
                    'When Actuator runs on its own `management.server.port`, the health check stays on `/`',
                    'Your own `JAVA_TOOL_OPTIONS` always wins',
                    'Connect a database on the canvas and read `DATABASE_URL` or the separate host and port variables',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Spring Boot app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL or MySQL on the canvas, connect it to the app, give the service enough memory and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds Maven and Gradle projects. If your repository has a Dockerfile, launchroom builds it and still sets `JAVA_TOOL_OPTIONS`.',
            },
            {
                q: 'Why does launchroom change the heap size?',
                a: 'By default the JVM uses 25 % of the container’s memory. launchroom raises it to 75 % so the service uses the memory you give it.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/other-languages#java-and-spring-boot', label: 'Spring Boot in the docs' },
            { href: '/docs/projects/scaling', label: 'Scaling' },
        ],
        related: ['dotnet', 'go', 'rust'],
    },
    {
        slug: 'dotnet',
        metaTitle: 'Deploy ASP.NET Core on your own server',
        metaDescription:
            'Deploy ASP.NET Core and .NET apps from git to your own server with launchroom: forwarded headers are on, so Request.Scheme is https and sign-in callbacks work.',
        label: '.NET',
        title: 'Deploy ASP.NET Core on your own server.',
        lead: 'Connect a repository and launchroom builds your .NET app with Railpack, or from your Dockerfile. It turns on forwarded headers, so `Request.Scheme` is `https` behind launchroom’s edge.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Forwarded headers',
                text: '`ASPNETCORE_FORWARDEDHEADERS_ENABLED=true`, so redirects and sign-in callbacks use your domain.',
            },
            {
                title: 'Dockerfiles',
                text: 'A Dockerfile build listens on port 8080, the .NET 8 default, unless it sets `EXPOSE`.',
            },
            {
                title: 'Port detection',
                text: 'When no port is set and the app listens on exactly one, launchroom sets it and deploys again.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up for .NET',
                points: [
                    'Detects .NET from your project file',
                    'Builds with Railpack, or with your Dockerfile when the repository has one',
                    'Sets `ASPNETCORE_FORWARDEDHEADERS_ENABLED=true`, also for Dockerfile builds',
                    'Your own variables always win',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Connect a database on the canvas and read its variables, such as `PGHOST` and `PGPASSWORD`, in your connection string',
                    'Rollouts are health-checked. If the new version fails, the old one keeps serving',
                ],
            },
        ],
        steps: {
            title: 'Deploy a .NET app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL or another database on the canvas, connect it to the app and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds .NET projects. If your repository has a Dockerfile, launchroom builds it and still turns on forwarded headers.',
            },
            {
                q: 'Why do sign-in redirects use http?',
                a: 'Behind a proxy, ASP.NET Core sees plain HTTP unless forwarded headers are on. launchroom turns them on through `ASPNETCORE_FORWARDEDHEADERS_ENABLED`.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/other-languages#net', label: '.NET in the docs' },
            { href: '/docs/builds/frameworks/dockerfiles', label: 'Dockerfiles' },
        ],
        related: ['spring-boot', 'go', 'rust'],
    },
    {
        slug: 'rust',
        metaTitle: 'Deploy Rust on your own server',
        metaDescription:
            'Deploy Rust web apps from git to your own server with launchroom: Rocket gets its address and port set, and other Rust servers build with Railpack.',
        label: 'Rust',
        title: 'Deploy Rust on your own server.',
        lead: 'Connect a repository and launchroom builds your Rust app with Railpack. Rocket apps get a preset that sets the address and port. Other Rust servers build with Railpack’s defaults.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Rocket preset',
                text: '`ROCKET_ADDRESS=0.0.0.0` and `ROCKET_PORT` follows the service’s port.',
            },
            {
                title: 'Other frameworks',
                text: 'Axum, Actix and others build with Railpack and no preset. Read `PORT` in your server.',
            },
            {
                title: 'Port detection',
                text: 'When no port is set and the app listens on exactly one, launchroom sets it and deploys again.',
            },
        ],
        sections: [
            {
                title: 'What launchroom sets up',
                points: [
                    'Rocket is detected from `rocket` in your dependencies',
                    'Other Rust apps build with Railpack’s defaults',
                    'Apps without a preset get `PORT=8080`',
                    'Your own variables always win',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Only Rocket has a preset. For other frameworks, listen on the `PORT` variable',
                    'With your own Dockerfile, launchroom builds it as it is and takes the port from `EXPOSE`',
                    'Connect a database on the canvas and read `DATABASE_URL`',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Rust app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas if your app needs one, connect it and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds Cargo projects. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Does it work with Axum or Actix?',
                a: 'Yes, with Railpack’s defaults and no preset. Listen on the `PORT` variable, or let launchroom detect a fixed port.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/other-languages#rust-with-rocket', label: 'Rust in the docs' },
            { href: '/docs/builds/frameworks/dockerfiles', label: 'Dockerfiles' },
        ],
        related: ['go', 'dotnet', 'spring-boot'],
    },
    {
        slug: 'go',
        metaTitle: 'Deploy Go on your own server',
        metaDescription:
            'Deploy Go web apps from git to your own server with launchroom. Railpack builds them from go.mod without a framework preset, and the port is detected for you.',
        label: 'Go',
        title: 'Deploy Go on your own server.',
        lead: 'Connect a repository and launchroom builds your Go app with Railpack. There is no Go preset: Railpack’s defaults build the binary, and launchroom handles the port, HTTPS, rollouts and databases around it.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Railpack’s defaults',
                text: 'The Go version comes from `go.mod`. launchroom adds no framework settings.',
            },
            {
                title: 'Port detection',
                text: 'A server on a fixed port such as `:8080` works. When no port is set and the app listens on exactly one, launchroom sets it and deploys again.',
            },
            {
                title: '`PORT=8080`',
                text: 'Without a preset, launchroom sets `PORT` to 8080.',
            },
        ],
        sections: [
            {
                title: 'What launchroom does for Go apps',
                points: [
                    'Builds with Railpack, which reads `go.mod`',
                    'Sets `PORT=8080` and detects the port the app listens on',
                    'Serves the app over HTTPS at launchroom’s edge',
                    'Health-checks new replicas before traffic moves',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Go apps have no preset, so there is no generated secret or release command. Set a release command in Settings → Deploy to run migrations',
                    'With your own Dockerfile, launchroom builds it as it is',
                    'Connect a database on the canvas and read `DATABASE_URL`',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Go app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL on the canvas if your app needs one, connect it and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds Go modules. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Is there a Go preset?',
                a: 'No. Go apps build with Railpack’s defaults, and launchroom detects the port.',
            },
            {
                q: 'Can I run a background worker from the same repository?',
                a: 'Yes. Add a worker on the canvas with its own start command. It runs the app’s image.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/other-languages#deno-and-go', label: 'Go in the docs' },
            { href: '/docs/builds/how-builds-work', label: 'How builds work' },
        ],
        related: ['rust', 'deno', 'bun', 'node'],
    },
    {
        slug: 'bun',
        metaTitle: 'Deploy Bun on your own server',
        metaDescription:
            'Deploy Bun apps from git to your own server with launchroom. Railpack builds them with bun.lock and workspace filters; launchroom checks the port.',
        label: 'Bun',
        title: 'Deploy Bun on your own server.',
        lead: 'Connect a repository and launchroom builds your Bun app with Railpack. There is no Bun preset. launchroom applies its Node server checks, builds Bun workspaces with a filter, and handles HTTPS and rollouts around the app.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Railpack’s defaults',
                text: 'Bun apps build with Railpack, and versions come from `bun.lock`.',
            },
            {
                title: 'Port checks',
                text: 'launchroom sets `PORT` and recognises `Bun.env.PORT` when it checks that your server reads it.',
            },
            {
                title: 'Workspaces',
                text: 'In a Bun workspace, launchroom runs `bun run --filter <app> build`.',
            },
        ],
        sections: [
            {
                title: 'What launchroom does for Bun apps',
                points: [
                    'Builds with Railpack’s defaults, reading `bun.lock`',
                    'Sets `PORT` and warns when your code listens on a fixed port without reading it',
                    'Builds workspace apps from the workspace root with `bun run --filter <app> build`',
                    'Serves the app over HTTPS at launchroom’s edge',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'The module that marks HTTPS requests as secure for Node servers is not added for Bun. Read `X-Forwarded-Proto` if your app needs the scheme',
                    'Pick the app’s folder as the root directory in a monorepo',
                    'With your own Dockerfile, launchroom builds it as it is',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Bun app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Add a database and deploy',
                    body: 'Add PostgreSQL or Redis on the canvas if your app needs one, connect it and press Deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds Bun apps. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Is there a Bun preset?',
                a: 'No. Bun apps build with Railpack’s defaults plus launchroom’s port checks.',
            },
            {
                q: 'Does it work with Hono on Bun?',
                a: 'Yes, as long as the server listens on `PORT` or on one fixed port that launchroom can detect.',
            },
        ],
        docs: [
            { href: '/docs/builds/how-builds-work#monorepos', label: 'Monorepos' },
            { href: '/docs/builds/frameworks/javascript#node-servers', label: 'Node servers' },
        ],
        related: ['node', 'deno', 'go'],
    },
    {
        slug: 'deno',
        metaTitle: 'Deploy Deno on your own server',
        metaDescription:
            'Deploy Deno apps from git to your own server with launchroom. Railpack builds them with no framework preset, and the port defaults to Deno.serve’s 8000.',
        label: 'Deno',
        title: 'Deploy Deno on your own server.',
        lead: 'Connect a repository and launchroom builds your Deno app with Railpack. There is no Deno preset beyond the port: launchroom sets `PORT` to 8000, where `Deno.serve` listens by default.',
        visual: { kind: 'connect' },
        facts: [
            {
                title: 'Port 8000',
                text: '`Deno.serve` listens on 8000 unless told otherwise, and launchroom uses the same default.',
            },
            {
                title: 'Port checks',
                text: 'launchroom recognises `Deno.env.get("PORT")` when it checks that your server reads the port.',
            },
            {
                title: 'Railpack’s defaults',
                text: 'Railpack builds the app. launchroom adds no framework settings.',
            },
        ],
        sections: [
            {
                title: 'What launchroom does for Deno apps',
                points: [
                    'Builds with Railpack’s defaults',
                    'Sets `PORT=8000`',
                    'Serves the app over HTTPS at launchroom’s edge',
                    'Health-checks new replicas before traffic moves',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Listen on the service’s port, from `Deno.env.get("PORT")` or the default 8000',
                    'With your own Dockerfile, launchroom builds it as it is',
                    'Connect a database on the canvas and read `DATABASE_URL`',
                ],
            },
        ],
        steps: {
            title: 'Deploy a Deno app',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a project from your repository',
                    body: 'Connect GitHub, GitLab, Gitea or Forgejo, or paste a public repository URL. launchroom shows what it detected before the first build, with an Override for each value.',
                },
                {
                    title: 'Deploy',
                    body: 'Press Deploy. Every push after that deploys.',
                },
            ],
        },
        faq: [
            {
                q: 'Do I need a Dockerfile?',
                a: 'No. Railpack builds Deno apps. If your repository has a Dockerfile, launchroom builds it instead.',
            },
            {
                q: 'Is there a Deno preset?',
                a: 'Only the default port. Everything else uses Railpack’s defaults.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/other-languages#deno-and-go', label: 'Deno in the docs' },
            { href: '/docs/builds/how-builds-work', label: 'How builds work' },
        ],
        related: ['bun', 'node', 'go'],
    },
];
