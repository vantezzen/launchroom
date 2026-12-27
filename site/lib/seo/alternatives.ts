import type { ComparisonRow, SeoPage } from './types';

/**
 * Comparison pages (docs/21 §8). Every claim about another product must be
 * current and sourced (the research notes list the source per platform, as of
 * December 2026), and every page says where the other product is the better
 * pick. Facts about launchroom come from content/docs. Keep it factual: no
 * security advisory counts, no past incidents, no "better than", and prices
 * only with their date in the comparison note.
 */

const PRICE_NOTE = 'Prices from the vendor’s page in December 2026.';

/** Rows that read the same on every page. */
const lr = {
    price: 'Free. You pay your server provider.',
    licence: 'MIT, with no paid edition',
    git: 'GitHub, GitLab, Gitea, Forgejo and any git server. Every push deploys',
    builds: 'Railpack with framework presets, your Dockerfile, or static files',
    previews:
        'A preview environment per pull request on GitHub, GitLab, Gitea and Forgejo, with its own database: new and empty, copied from a backup, or shared',
    databases:
        'PostgreSQL, MySQL, MariaDB, Redis, Valkey, MongoDB and ClickHouse, backed up daily to your own S3-compatible bucket. Point-in-time recovery for PostgreSQL',
    firewall: 'The OWASP Core Rule Set in front of every public service, in Block mode by default',
    vulns: 'Packages of every live service checked against OSV and the CISA list of exploited vulnerabilities',
    servers:
        'Add a Linux machine or a Mac with one command. Servers join a private WireGuard network, and the dashboard never logs in over SSH',
    dashboard: 'Web dashboard, plus a CLI, an API and an MCP server for coding tools',
    analytics: 'Requests, errors, top paths and bot traffic per service, measured at the edge',
} as const;

function row(topic: string, launchroom: string, them: string): ComparisonRow {
    return { topic, launchroom, them };
}

export const alternativePages: SeoPage[] = [
    {
        slug: 'vercel',
        metaTitle: 'A self-hosted Vercel alternative: launchroom',
        metaDescription:
            'launchroom gives your own server push deploys, a preview per pull request with its own database, managed databases and backups. Free and MIT licensed.',
        label: 'Vercel',
        title: 'A Vercel alternative on your own server.',
        lead: 'launchroom builds your app on every push and gives each pull request a preview with its own address and database. It runs on a server you rent or own, with Postgres, Redis and workers next to your app.',
        visual: { kind: 'preview' },
        facts: [
            {
                title: 'Next.js as a server',
                text: 'Next.js builds with launchroom’s deployment adapter and runs as a Node.js server in a container.',
            },
            {
                title: 'Databases on the same canvas',
                text: 'Add PostgreSQL or Redis next to your app and connect them with a line. The app receives the credentials.',
            },
            {
                title: 'Imports from Vercel',
                text: 'launchroom reads your projects, variables, domains and cron jobs, and copies Marketplace Postgres with its data.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want your apps, databases and workers on servers you control',
                    'Your app runs as a server: Next.js, Remix, Nuxt, SvelteKit or Astro with a Node adapter',
                    'You want previews with their own database without a third-party integration',
                    'You’re comfortable renting a VPS and keeping it updated',
                ],
            },
            {
                title: 'Who Vercel fits',
                points: [
                    'You want no server to run or patch',
                    'Your traffic is global and benefits from an edge network',
                    'Your project relies on Vercel Functions, Edge Middleware or Edge Config',
                ],
            },
        ],
        comparison: {
            them: 'Vercel',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Vercel’s infrastructure only'),
                row(
                    'Price',
                    lr.price,
                    'Hobby is free for personal, non-commercial use with fixed limits. Pro is $20 a month per developer seat with $20 of usage included, then billed by usage',
                ),
                row('Licence', lr.licence, 'Proprietary platform. Next.js and the Vercel CLI are open source'),
                row('Git deploys', lr.git, 'GitHub, GitLab and Bitbucket. Every push deploys'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'A preview deployment for every branch and pull request, with comments. A database per preview comes from Marketplace integrations such as Neon',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Blob storage and Edge Config first-party. Postgres and Redis come from Marketplace partners, with their backups',
                ),
                row(
                    'Web firewall',
                    lr.firewall,
                    'Vercel Firewall with DDoS mitigation on every plan, custom rules by plan and a managed OWASP ruleset on Enterprise',
                ),
                row('Regions', 'Where your servers are', '126 points of presence and 19 compute regions'),
                row('Web dashboard', lr.dashboard, 'Web dashboard and CLI'),
            ],
        },
        theyAreBetter: [
            'A global edge network with points of presence in 51 countries. launchroom serves from the servers you add',
            'Next.js support from the team that builds Next.js',
            'Scaling for traffic spikes and scale to zero, with no capacity planning',
            'No server to rent, patch or back up',
            'A mature, widely used product',
        ],
        faq: [
            {
                q: 'Can I move my Vercel projects to launchroom?',
                a: 'Yes. The Vercel import reads projects, build settings, environment variables, custom domains and cron jobs with an access token, and copies Postgres from Neon, Supabase, Prisma, Nile and Aiven with its data. The Vercel migration guide has every step.',
            },
            {
                q: 'Does launchroom run Vercel Functions?',
                a: 'No. launchroom runs servers. A project that only serves functions, with no framework that runs a server, can’t be imported, and the review names its function paths.',
            },
            {
                q: 'What happens to ISR and the image cache?',
                a: 'Next.js keeps its ISR and image cache inside the container. With more than one replica, ISR and `revalidateTag` need a shared cache handler.',
            },
            {
                q: 'How big a server do I need?',
                a: 'A VPS with 2 vCPU and 4 GB of memory runs the dashboard, the builds and a few apps. 2 GB is the minimum.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/nextjs', label: 'Next.js on launchroom' },
            { href: '/docs/projects/previews', label: 'Previews' },
            { href: '/migrate/vercel', label: 'Migrate from Vercel' },
        ],
    },
    {
        slug: 'heroku',
        metaTitle: 'A self-hosted Heroku alternative: launchroom',
        metaDescription:
            'launchroom brings git push deploys, workers, release commands, Postgres and previews to your own server. Free, MIT licensed, with an importer for Heroku.',
        label: 'Heroku',
        title: 'A Heroku alternative on your own server.',
        lead: 'launchroom deploys every push, runs your web and worker processes, and runs a release command before traffic moves. Databases, backups and a preview per pull request come with it. It runs on servers you rent or own.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Processes become services',
                text: 'The web process is an app, other processes run as workers from the same image.',
            },
            {
                title: 'Release commands',
                text: 'A release command runs once per deploy in the new image. If it fails, the old version keeps serving.',
            },
            {
                title: 'Imports from Heroku',
                text: 'Pipelines, config vars, Postgres with its data and custom domains come across with a read-only authorization.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You like Heroku’s workflow and want it on servers you control',
                    'You run several apps and databases and want one monthly server bill',
                    'You want backups in your own S3 storage',
                ],
            },
            {
                title: 'Who Heroku fits',
                points: [
                    'You want no servers to patch and a vendor with support contracts and SLAs',
                    'You need compliance features such as Shield Private Spaces',
                    'You rely on add-ons from the Elements marketplace',
                ],
            },
        ],
        comparison: {
            them: 'Heroku',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Heroku’s infrastructure, on AWS'),
                row(
                    'Price',
                    lr.price,
                    'No free plan. Eco dynos $5 a month for a shared pool of hours, Basic $7 a month per dyno, add-ons priced separately',
                ),
                row('Licence', lr.licence, 'Proprietary platform. Buildpacks and the CLI are open source'),
                row('Git deploys', lr.git, '`git push heroku main` and GitHub with automatic deploys'),
                row('Builds', lr.builds, 'Classic and Cloud Native Buildpacks, Docker builds through `heroku.yml`'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'Review Apps for GitHub through Pipelines, each with the add-ons from `app.json`',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Heroku Postgres, Key-Value Store and Kafka, with backups stored by Heroku. Other engines through add-ons',
                ),
                row('Web firewall', lr.firewall, 'Through a third-party add-on'),
                row('Web dashboard', lr.dashboard, 'Heroku Dashboard and CLI'),
            ],
        },
        theyAreBetter: [
            'More than 15 years in production and a polished Pipelines workflow',
            'A large add-on marketplace',
            'Managed Postgres with Continuous Protection and compliance-ready Private Spaces',
            'No servers to operate, with Salesforce-backed support',
            'A large community',
        ],
        faq: [
            {
                q: 'Can I import my Heroku apps?',
                a: 'Yes. With a `read-protected` authorization launchroom reads pipelines, process types, config vars, Postgres and domains, and changes nothing at Heroku. The Heroku migration guide has every step.',
            },
            {
                q: 'Do my buildpack apps still build?',
                a: 'Apps on Heroku’s official language buildpacks build with launchroom’s own framework detection. Container-stack apps build the Dockerfile from `heroku.yml`.',
            },
            {
                q: 'What about Heroku Scheduler?',
                a: 'Heroku has no API for Scheduler jobs, so the import asks for each schedule. Scheduled jobs run as cron jobs on launchroom.',
            },
        ],
        docs: [
            { href: '/migrate/heroku', label: 'Migrate from Heroku' },
            { href: '/docs/projects/cron-jobs', label: 'Cron jobs' },
            { href: '/docs/getting-started/install', label: 'Install launchroom' },
        ],
    },
    {
        slug: 'railway',
        metaTitle: 'A self-hosted Railway alternative: launchroom',
        metaDescription:
            'launchroom puts apps, databases, workers and cron jobs on a canvas on your own server, with previews per pull request and backups to your S3. Free and MIT.',
        label: 'Railway',
        title: 'A Railway alternative on your own server.',
        lead: 'launchroom puts each project on a canvas: apps, databases, workers and cron jobs, connected with lines. References such as `${{postgres.DATABASE_URL}}` work as you know them. It all runs on servers you rent or own.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'A canvas per project',
                text: 'Draw a connection from an app to a database and the app receives the credentials.',
            },
            {
                title: 'Environments and previews',
                text: 'Staging is a copy of production, and every pull request gets a preview with its own database.',
            },
            {
                title: 'Imports from Railway',
                text: 'Services, environments, references, volumes, domains and database data come across with an account token.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You like Railway’s canvas and want it on servers you control',
                    'You want a fixed server bill instead of usage billing',
                    'You want database backups in your own S3 storage',
                ],
            },
            {
                title: 'Who Railway fits',
                points: [
                    'You want no server to run',
                    'You want replicas in several regions',
                    'You want to pay per second of use, with a free plan that needs no card',
                ],
            },
        ],
        comparison: {
            them: 'Railway',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Railway’s own hardware'),
                row(
                    'Price',
                    lr.price,
                    'Free plan with $5 of usage a month. Hobby $5 a month and Pro $20 a month per workspace, each with that much usage included, then billed per second',
                ),
                row('Licence', lr.licence, 'Proprietary platform. Its builder Railpack is MIT licensed'),
                row('Git deploys', lr.git, 'GitHub. Every push deploys'),
                row('Builds', lr.builds, 'Railpack or your Dockerfile'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'A pull request environment with a copy of every service in the project',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'One-click Postgres, MySQL, MongoDB and Redis. Volume backups on Pro and Enterprise, stored by Railway',
                ),
                row('Web firewall', lr.firewall, 'Layer 4 DDoS mitigation and an Under Attack Mode challenge'),
                row('Regions', 'Where your servers are', 'Replicas in regions across the US, EU and Southeast Asia'),
            ],
        },
        theyAreBetter: [
            'No servers to run or maintain',
            'Multi-region replicas routed to the nearest region',
            'Per-second billing and a free plan without a card',
            'Years of production use',
        ],
        faq: [
            {
                q: 'Can I import my Railway projects?',
                a: 'Yes. With an account or team token, launchroom reads services, environments, variables with their references, volumes, domains and Storage Buckets, and copies PostgreSQL, MySQL, MariaDB and MongoDB data. The Railway migration guide has every step.',
            },
            {
                q: 'Do Railway references keep working?',
                a: 'References between services, such as `${{Postgres.DATABASE_URL}}`, become launchroom references to the imported service. `RAILWAY_*` variables are dropped and launchroom sets its own.',
            },
            {
                q: 'Can services sleep when nobody uses them?',
                a: 'Yes. Hibernation stops a service after a time without requests and starts it on the next one. Previews hibernate by default.',
            },
        ],
        docs: [
            { href: '/docs/projects/canvas-and-services', label: 'Canvas and services' },
            { href: '/docs/projects/variables', label: 'Variables and references' },
            { href: '/migrate/railway', label: 'Migrate from Railway' },
        ],
    },
    {
        slug: 'coolify',
        metaTitle: 'A Coolify alternative: launchroom compared',
        metaDescription:
            'launchroom and Coolify both deploy apps and databases to your own servers. Compare previews, backups, the web firewall, multiple servers and imports.',
        label: 'Coolify',
        title: 'launchroom and Coolify, side by side.',
        lead: 'Both are free, open-source platforms that deploy apps and databases to your own servers. They differ in how much you set up. launchroom is managed: backups, restore tests, the web firewall, preview databases and the network between servers come with it. Coolify leaves more of those choices to you.',
        visual: { kind: 'servers' },
        facts: [
            {
                title: 'Backups run without a schedule from you',
                text: 'Connect S3 storage once. Every production database is then backed up daily, and launchroom restores a backup each week to check it.',
            },
            {
                title: 'Previews with their own database',
                text: 'Each preview gets a new database, a copy from a backup, or a shared one, as you choose.',
            },
            {
                title: 'Imports from Coolify',
                text: 'Projects, apps, Compose services, databases with their data and domains come across with a read token.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want each preview to run against its own database',
                    'You want backups, restore tests and a web firewall to work without configuring each one',
                    'You want to add servers at home or behind NAT without opening ports',
                ],
            },
            {
                title: 'Who Coolify fits',
                points: [
                    'You want to choose and configure the parts yourself, such as the proxy, the registry and the load balancer',
                    'You want a project with years of production use and a large community',
                    'You want hundreds of one-click services',
                    'You want a hosted control plane: Coolify Cloud manages the dashboard for servers you bring',
                ],
            },
        ],
        comparison: {
            them: 'Coolify',
            note: PRICE_NOTE,
            rows: [
                row(
                    'Where it runs',
                    'Your own servers',
                    'Your own servers, with the dashboard self-hosted or on Coolify Cloud',
                ),
                row(
                    'Price',
                    lr.price,
                    'Free self-hosted. Coolify Cloud from $5 a month for 2 servers, $3 per extra server',
                ),
                row('Licence', lr.licence, 'Apache-2.0'),
                row(
                    'How servers are controlled',
                    'launchroomd on each server connects out. No SSH',
                    'SSH from the dashboard, with an optional Sentinel container for metrics',
                ),
                row(
                    'Setting up backups',
                    'On for every production database once S3 storage is connected. Restored and checked every week',
                    'You add a schedule for each database, and test restores yourself',
                ),
                row(
                    'One app on several servers',
                    'launchroom sets up the private network, the image registry and the routing',
                    'You provide a registry and a load balancer. Each server needs access to the registry',
                ),
                row('Builds', lr.builds, 'Nixpacks, Railpack, static, Dockerfile and Docker Compose'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'Previews on GitHub, GitLab, Gitea and Bitbucket, removed when the pull request closes. No separate database per preview',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Nine engines including KeyDB and Dragonfly. Scheduled dumps to S3, SFTP, FTPS or WebDAV',
                ),
                row('Web firewall', lr.firewall, 'Not built in'),
                row(
                    'Vulnerability checks',
                    lr.vulns,
                    'Opt-in image scanning with Syft and Grype per server, with an optional deploy gate',
                ),
                row('Multiple servers', lr.servers, 'Servers connected over SSH, with an optional build server'),
            ],
        },
        theyAreBetter: [
            'Years of production use and the largest community in this space, with about 68,000 GitHub stars',
            'About 400 one-click service templates',
            'More database engines and more backup destinations',
            'A hosted control plane option, Coolify Cloud',
        ],
        faq: [
            {
                q: 'Can I import my Coolify projects?',
                a: 'Yes. With an API token that has the read and read:sensitive permissions, launchroom reads projects, apps, Compose services, databases and domains. The Coolify migration guide has every step.',
            },
            {
                q: 'Can I try launchroom on the server that runs Coolify?',
                a: 'Yes. Install with `--side-by-side` and Coolify keeps ports 80 and 443 until you switch. Switch back undoes the switch.',
            },
            {
                q: 'Does launchroom support Docker Compose?',
                a: 'You can import a Compose file into a project. Its services become ordinary launchroom services on the canvas, with environments, previews and backups.',
            },
        ],
        docs: [
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
            { href: '/docs/how-it-works/architecture', label: 'How launchroom works' },
            { href: '/migrate/coolify', label: 'Migrate from Coolify' },
        ],
    },
    {
        slug: 'render',
        metaTitle: 'A self-hosted Render alternative: launchroom',
        metaDescription:
            'launchroom runs web services, workers, cron jobs, static sites and databases on your own server, with previews per pull request. Free and MIT licensed.',
        label: 'Render',
        title: 'A Render alternative on your own server.',
        lead: 'launchroom runs web services, workers, cron jobs, static sites and databases on servers you rent or own. Every push deploys, and each pull request gets a preview with its own database.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Config next to your code',
                text: 'A `launchroom.json` in the repository describes services, health checks, replicas and domains.',
            },
            {
                title: 'Point-in-time recovery',
                text: 'PostgreSQL restores to any second inside its window, from backups in your own bucket.',
            },
            {
                title: 'Imports from Render',
                text: 'Services, environment groups, secret files, `render.yaml` and Postgres with its data come across.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want your services and databases on servers you control',
                    'You want full previews per pull request without a paid workspace plan',
                    'You want backups in your own S3 storage',
                ],
            },
            {
                title: 'Who Render fits',
                points: [
                    'You want no servers to patch',
                    'You want horizontal autoscaling and several regions',
                    'You want managed Postgres run by a vendor',
                ],
            },
        ],
        comparison: {
            them: 'Render',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Render’s infrastructure'),
                row(
                    'Price',
                    lr.price,
                    'Hobby workspace $0 plus compute, Pro $25 a month plus compute. Web services from $7 a month, Postgres from $6',
                ),
                row('Licence', lr.licence, 'Proprietary'),
                row('Git deploys', lr.git, 'GitHub, GitLab and Bitbucket, on commit or after CI checks pass'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'Preview environments with every service and datastore on Pro and up. Single-service previews on Hobby',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Render Postgres with point-in-time recovery and Key Value. Backups are stored by Render',
                ),
                row('Web firewall', lr.firewall, 'Cloudflare-backed DDoS protection and inbound IP rules'),
                row(
                    'Request metrics',
                    lr.analytics,
                    'Request counts by status, host and path. Latency percentiles on Pro',
                ),
                row('Regions', 'Where your servers are', 'Five regions in the US, Europe and Asia'),
            ],
        },
        theyAreBetter: [
            'Mature managed Postgres with point-in-time recovery, run for you',
            'Horizontal autoscaling with no capacity planning',
            'No servers to patch or monitor',
            'A larger user base and track record',
        ],
        faq: [
            {
                q: 'Can I import from Render?',
                a: 'Yes. With an API key, launchroom reads projects, services, environment groups, secret files and `render.yaml`, and copies Render Postgres with its data. The Render migration guide has every step.',
            },
            {
                q: 'Does launchroom have something like Blueprints?',
                a: 'A `launchroom.json` in your repository manages the service settings it names, per environment and for previews. Secret values stay in the dashboard.',
            },
            {
                q: 'What happens to disks?',
                a: 'Render disks become volumes of the same size, created empty. Upload their files after the import.',
            },
        ],
        docs: [
            { href: '/docs/config-as-code', label: 'launchroom.json' },
            { href: '/docs/databases/point-in-time-recovery', label: 'Point-in-time recovery' },
            { href: '/migrate/render', label: 'Migrate from Render' },
        ],
    },
    {
        slug: 'netlify',
        metaTitle: 'A self-hosted Netlify alternative: launchroom',
        metaDescription:
            'launchroom deploys static sites and server-rendered apps on your own server, with a preview per pull request and Postgres next to your app. Free and MIT.',
        label: 'Netlify',
        title: 'A Netlify alternative on your own server.',
        lead: 'launchroom serves static sites and server-rendered apps from servers you rent or own. Every push deploys, every pull request gets a preview, and databases run next to your app.',
        visual: { kind: 'preview' },
        facts: [
            {
                title: 'Static and server apps',
                text: 'Static builds are served as static sites. Next.js, Remix and Nuxt run as servers.',
            },
            {
                title: 'A database per preview',
                text: 'Each preview starts with a new database, a copy from a backup, or a shared one.',
            },
            {
                title: 'Imports from Netlify',
                text: 'Sites, build settings, variables by deploy context, Netlify Database and domains come across.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want sites, APIs and databases on servers you control',
                    'Your app runs as a server, or is a static site without functions',
                    'You want a fixed server bill',
                ],
            },
            {
                title: 'Who Netlify fits',
                points: [
                    'Your site is static or Jamstack and benefits from a global CDN',
                    'You use Netlify Functions, Edge Functions, Forms or Identity',
                    'You want no server to run',
                ],
            },
        ],
        comparison: {
            them: 'Netlify',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Netlify’s infrastructure'),
                row(
                    'Price',
                    lr.price,
                    'Free with 300 credits a month. Personal $9 a month and Pro $20 a month with more credits',
                ),
                row('Licence', lr.licence, 'Proprietary platform. CLI and adapters are open source'),
                row('Git deploys', lr.git, 'GitHub, GitLab, Bitbucket and Azure DevOps'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'Unlimited deploy previews. With Netlify Database, each preview gets its own database branch',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Netlify Database, Postgres built on Neon, and Blobs for files',
                ),
                row(
                    'Web firewall',
                    lr.firewall,
                    'IP and geo traffic rules and rate limiting. Managed WAF rules on Enterprise',
                ),
                row(
                    'Functions',
                    'Runs apps as servers. Functions aren’t supported',
                    'Serverless, edge and scheduled functions',
                ),
            ],
        },
        theyAreBetter: [
            'A global CDN with edge functions and nothing to operate',
            'A free tier for static sites with unlimited deploy previews',
            'Built-in Forms, Identity and a large set of build plugins',
            'A mature platform',
        ],
        faq: [
            {
                q: 'Can I import my Netlify sites?',
                a: 'Yes. With a personal access token, launchroom reads sites, build settings, variables, Netlify Database and domains. Sites with server frameworks become apps, the rest become static sites. The Netlify migration guide has every step.',
            },
            {
                q: 'What about Netlify Functions and Forms?',
                a: 'launchroom runs apps as servers and doesn’t run functions. A static site with functions can’t be imported. Forms stop collecting submissions after the move.',
            },
            {
                q: 'Do redirects come across?',
                a: 'A rule that sends every path of a domain to another host becomes that domain’s redirect. Rules for single paths are listed in the review as not carried over.',
            },
        ],
        docs: [
            { href: '/docs/projects/previews', label: 'Previews' },
            { href: '/docs/builds/how-builds-work', label: 'How builds work' },
            { href: '/migrate/netlify', label: 'Migrate from Netlify' },
        ],
    },
    {
        slug: 'dokploy',
        metaTitle: 'A Dokploy alternative: launchroom compared',
        metaDescription:
            'launchroom and Dokploy both deploy apps and databases to your own servers. Compare licences, previews, backups, the web firewall and multiple servers.',
        label: 'Dokploy',
        title: 'launchroom and Dokploy, side by side.',
        lead: 'Both deploy apps, Compose stacks and databases to your own servers. launchroom is MIT licensed with no paid edition, runs its own program on each server instead of SSH, and gives each preview its own database.',
        visual: { kind: 'servers' },
        facts: [
            {
                title: 'One licence for everything',
                text: 'The dashboard, launchroomd, the installer and the CLI are MIT licensed. There is no paid edition.',
            },
            {
                title: 'Previews on four git hosts',
                text: 'GitHub, GitLab, Gitea and Forgejo pull requests get previews with their own database.',
            },
            {
                title: 'Imports from Dokploy',
                text: 'Apps, Compose stacks, databases with their data, variables and domains come across with an API key.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want every feature under one open-source licence',
                    'You want previews with their own database on more than GitHub',
                    'You want a web firewall and vulnerability checks built in',
                ],
            },
            {
                title: 'Who Dokploy fits',
                points: [
                    'You want hundreds of templates and many builder choices',
                    'You need SSO, SCIM or audit logs from a vendor with an enterprise plan',
                    'You want a hosted dashboard or hosted servers',
                ],
            },
        ],
        comparison: {
            them: 'Dokploy',
            note: PRICE_NOTE,
            rows: [
                row(
                    'Where it runs',
                    'Your own servers',
                    'Your own servers, or hosted through Dokploy Connect and Dokploy Cloud',
                ),
                row(
                    'Price',
                    lr.price,
                    'Free self-hosted. Connect from $4.50 a month per server. Cloud with a server from $19.99 a month',
                ),
                row(
                    'Licence',
                    lr.licence,
                    'Apache-2.0, with SSO, SCIM, audit logs and other enterprise features under a source-available licence',
                ),
                row(
                    'How servers are controlled',
                    'launchroomd on each server connects out. No SSH',
                    'SSH to remote servers, Docker Swarm for several nodes',
                ),
                row('Builds', lr.builds, 'Nixpacks, Railpack, Heroku and Paketo buildpacks, static and Dockerfile'),
                row('Previews per pull request', lr.previews, 'GitHub pull requests, 3 previews per app by default'),
                row(
                    'Databases and backups',
                    lr.databases,
                    'PostgreSQL, MySQL, MariaDB, MongoDB, Redis and libSQL. Backups of databases and volumes to S3',
                ),
                row('Web firewall', lr.firewall, 'Not built in. Fail2ban for SSH'),
                row('Vulnerability checks', lr.vulns, 'Not built in'),
                row('Multiple servers', lr.servers, 'Remote servers, build servers and Docker Swarm nodes'),
            ],
        },
        theyAreBetter: [
            'About 700 templates',
            'More builder choices and integrations with secret managers such as Vault, Infisical and Doppler',
            'A company behind it with hosted options and enterprise features',
            'A larger community, with about 39,000 GitHub stars',
        ],
        faq: [
            {
                q: 'Can I import my Dokploy projects?',
                a: 'Yes. With an owner or admin API key, launchroom reads apps, Compose stacks written in Dokploy, databases with their S3 backups, variables and domains. The Dokploy migration guide has every step.',
            },
            {
                q: 'Can I install launchroom on the server that runs Dokploy?',
                a: 'Yes. Install with `--side-by-side`. launchroom runs beside Dokploy’s swarm without joining it, and Dokploy keeps ports 80 and 443 until you switch.',
            },
            {
                q: 'Does launchroom use Docker Swarm?',
                a: 'No. launchroomd on each server runs containers from a signed description, and servers talk over a private WireGuard network.',
            },
        ],
        docs: [
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
            { href: '/docs/servers/add-a-server', label: 'Add a server' },
            { href: '/migrate/dokploy', label: 'Migrate from Dokploy' },
        ],
    },
    {
        slug: 'fly',
        metaTitle: 'A self-hosted Fly.io alternative: launchroom',
        metaDescription:
            'launchroom runs your apps, workers and Postgres on your own servers, with push deploys and a preview per pull request. Free, MIT, with a Fly.io importer.',
        label: 'Fly.io',
        title: 'A Fly.io alternative on your own server.',
        lead: 'launchroom builds your app on every push and runs it with its workers and databases on servers you rent or own. Each pull request gets a preview with its own database, set up from the dashboard.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Push to deploy',
                text: 'Connect a repository once. Every push builds and deploys, without a CI workflow.',
            },
            {
                title: 'Previews built in',
                text: 'Turn previews on in the project settings. Each pull request gets its own address and database.',
            },
            {
                title: 'Imports from Fly.io',
                text: 'Apps, process groups, scheduled Machines, volumes and domains come across with a read-only token.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want your apps and databases on servers you control',
                    'You want push deploys and previews without writing a CI workflow',
                    'Your users are close to one or a few locations',
                ],
            },
            {
                title: 'Who Fly.io fits',
                points: [
                    'You want the same app in many regions near your users',
                    'You want micro-VMs that start fast and scale to zero',
                    'You want HA Postgres run by a vendor',
                ],
            },
        ],
        comparison: {
            them: 'Fly.io',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Fly.io’s own hardware'),
                row('Price', lr.price, 'Pay as you go, billed per second of use'),
                row('Licence', lr.licence, 'Proprietary platform. The flyctl CLI is open source'),
                row('Git deploys', lr.git, 'GitHub Actions running `flyctl deploy`'),
                row('Builds', lr.builds, 'Docker images. `fly launch` generates a Dockerfile for many frameworks'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'A GitHub Action that creates a review app per pull request, without a database by default',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Managed Postgres with failover and point-in-time restore. Redis and object storage from partners',
                ),
                row(
                    'Regions',
                    'Where your servers are',
                    '17 regions with Anycast routing and a private network between them',
                ),
                row('Web dashboard', lr.dashboard, 'A dashboard, with the flyctl CLI as the main workflow'),
            ],
        },
        theyAreBetter: [
            'Apps in 17 regions with Anycast routing. launchroom serves from the servers you add',
            'Micro-VMs that boot fast and scale to zero',
            'Canary and blue-green deploy strategies',
            'HA Managed Postgres with automatic failover, run for you',
            'A long track record',
        ],
        faq: [
            {
                q: 'Can I import my Fly.io apps?',
                a: 'Yes. With a read-only token, launchroom reads apps, process groups, scheduled Machines, `[env]` values, volumes and domains. Secrets need pasting, because Fly never hands them out. The Fly.io migration guide has every step.',
            },
            {
                q: 'How does database data come across?',
                a: 'Fly databases sit on a private network launchroom can’t reach. Open a proxy with `fly mpg proxy` or `fly proxy`, dump with `pg_dump -Fc` and upload the file.',
            },
            {
                q: 'Can services sleep when idle?',
                a: 'Yes. Hibernation stops a service after a time without requests and starts it on the next one, usually in under two seconds.',
            },
        ],
        docs: [
            { href: '/migrate/fly', label: 'Migrate from Fly.io' },
            { href: '/docs/projects/hibernation', label: 'Hibernation' },
            { href: '/docs/projects/scaling', label: 'Scaling' },
        ],
    },
    {
        slug: 'laravel-forge',
        metaTitle: 'A Laravel Forge alternative: launchroom',
        metaDescription:
            'launchroom deploys Laravel to your own servers in containers, with previews per pull request, managed databases and backups. Free and MIT licensed.',
        label: 'Laravel Forge',
        title: 'A Laravel Forge alternative you host yourself.',
        lead: 'launchroom deploys Laravel to your own servers in containers. It runs migrations before traffic moves, runs queue workers and the scheduler, and gives each pull request a preview with its own database.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Laravel without a Dockerfile',
                text: 'launchroom detects Laravel, picks the PHP version and extensions from your lock file and serves it with FrankenPHP.',
            },
            {
                title: 'Workers and the scheduler',
                text: 'Queue workers, Horizon, the scheduler and Reverb run as workers from the same image.',
            },
            {
                title: 'Self-hosted control plane',
                text: 'The dashboard runs on your server too. Nothing depends on a hosted service.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want the dashboard on your own server as well as the apps',
                    'You want previews per pull request with their own database',
                    'You run apps in other languages next to Laravel',
                ],
            },
            {
                title: 'Who Forge fits',
                points: [
                    'You want servers provisioned at your cloud provider from the dashboard',
                    'You want PHP on the server itself, without containers',
                    'You want a hosted service from the Laravel team',
                ],
            },
        ],
        comparison: {
            them: 'Laravel Forge',
            note: PRICE_NOTE,
            rows: [
                row(
                    'Where it runs',
                    'Your own servers, dashboard included',
                    'Your cloud accounts or Laravel VPS, managed from Forge’s hosted dashboard',
                ),
                row('Price', lr.price, 'Hobby $12 a month, Growth $19, Business $39, plus your servers'),
                row('Licence', lr.licence, 'Proprietary service'),
                row(
                    'How servers are controlled',
                    'launchroomd on each server connects out. No SSH',
                    'SSH as root with a key per server',
                ),
                row(
                    'How apps run',
                    'Containers built from your repository',
                    'A deploy script on the server, without containers',
                ),
                row('Previews per pull request', lr.previews, 'Not built in'),
                row(
                    'Databases and backups',
                    lr.databases,
                    'MySQL, MariaDB and Postgres on your servers, or managed clusters. Scheduled backups to S3 on Business',
                ),
                row('Web firewall', lr.firewall, 'UFW port and IP rules'),
                row('Vulnerability checks', lr.vulns, 'Through the Aikido integration'),
                row(
                    'Multiple servers',
                    lr.servers,
                    'Unlimited servers on Growth and up, with load balancers and private networks',
                ),
            ],
        },
        theyAreBetter: [
            'More than ten years of use at large scale',
            'Deep PHP and Laravel tooling: PHP versions, Octane, Horizon and queues on the server itself',
            'Servers provisioned at your cloud provider or as Laravel VPS from the dashboard',
            'Managed database clusters with read replicas',
            'A large community',
        ],
        faq: [
            {
                q: 'Can I import my Forge sites?',
                a: 'There is no Forge importer. Move each app with the steps in Move apps from another platform: create it, copy its variables, import its database, then switch DNS.',
            },
            {
                q: 'Does launchroom run Horizon and the scheduler?',
                a: 'Yes. `php artisan horizon`, `queue:work`, `schedule:work` and `reverb:start` run as workers from the app’s image, with its variables.',
            },
            {
                q: 'Does it work with Octane?',
                a: 'launchroom serves Laravel with FrankenPHP. Run your own setup with a Dockerfile in the repository, and launchroom builds it.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/laravel', label: 'Laravel on launchroom' },
            { href: '/docs/migrate/from-another-platform', label: 'Move apps from another platform' },
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
        ],
    },
    {
        slug: 'laravel-cloud',
        metaTitle: 'A self-hosted Laravel Cloud alternative: launchroom',
        metaDescription:
            'launchroom deploys Laravel and other frameworks to your own server, with previews per pull request, databases, a web firewall and request analytics. Free.',
        label: 'Laravel Cloud',
        title: 'A Laravel Cloud alternative on your own server.',
        lead: 'launchroom gives your own server what a managed platform does for Laravel: push deploys, migrations before traffic moves, workers, databases, a web firewall and a preview per pull request with its own database.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Migrations before traffic moves',
                text: '`php artisan migrate --force` runs once per deploy in the new image. If it fails, the old version keeps serving.',
            },
            {
                title: 'Previews with a database',
                text: 'Each pull request gets a new database, a copy from a backup, or a shared one.',
            },
            {
                title: 'Hibernation',
                text: 'Services can stop while idle and start on the next request. Previews hibernate by default.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want your Laravel apps and databases on servers you control',
                    'You want a fixed server bill instead of usage billing',
                    'You’re comfortable renting a VPS and keeping it updated',
                ],
            },
            {
                title: 'Who Laravel Cloud fits',
                points: [
                    'You want no server to maintain',
                    'You want autoscaling and scale to zero billed per second',
                    'You want first-party integrations such as managed queues and Nightwatch',
                ],
            },
        ],
        comparison: {
            them: 'Laravel Cloud',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Laravel’s infrastructure in 9 regions'),
                row(
                    'Price',
                    lr.price,
                    'Starter $5 a month plus usage, Growth $20 a month plus usage, Business $200 a month plus usage',
                ),
                row('Licence', lr.licence, 'Proprietary service'),
                row('Git deploys', lr.git, 'GitHub, GitLab and Bitbucket'),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'Preview environments with their own MySQL or Postgres cluster by default. One app on Starter',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Laravel MySQL, Serverless Postgres and Valkey, with automated backups kept by Laravel Cloud',
                ),
                row(
                    'Web firewall',
                    lr.firewall,
                    'DDoS mitigation on every plan. WAF on Growth, rate-limiting rules on Business',
                ),
                row('Request analytics', lr.analytics, 'Request counts, status codes and timings per page'),
                row(
                    'Scaling',
                    'Replicas across your servers, rolled one at a time',
                    'Autoscaling replicas and scale to zero',
                ),
            ],
        },
        theyAreBetter: [
            'No server to maintain, with autoscaling and scale to zero',
            'First-party Laravel integrations such as managed queues, Octane, Reverb and Nightwatch',
            'Edge networking and DDoS mitigation from Laravel',
            'A team behind it that builds Laravel',
        ],
        faq: [
            {
                q: 'Does launchroom need a Dockerfile for Laravel?',
                a: 'No. launchroom builds Laravel with Railpack and its Laravel preset. If your repository has a Dockerfile, launchroom builds that instead.',
            },
            {
                q: 'Can I move from Laravel Cloud?',
                a: 'There is no Laravel Cloud importer. Move each app with the steps in Move apps from another platform, and import the database from a dump.',
            },
            {
                q: 'Can I run several replicas?',
                a: 'Yes, for apps without a volume. Keep sessions and cache in the database or Redis, and launchroom rolls deploys one replica at a time.',
            },
        ],
        docs: [
            { href: '/docs/builds/frameworks/laravel', label: 'Laravel on launchroom' },
            { href: '/docs/projects/previews', label: 'Previews' },
            { href: '/docs/migrate/from-another-platform', label: 'Move apps from another platform' },
        ],
    },
    {
        slug: 'dokku',
        metaTitle: 'A Dokku alternative with a web dashboard: launchroom',
        metaDescription:
            'launchroom and Dokku both deploy apps with git on your own server. Compare the dashboard, previews, databases and backups, and multiple servers.',
        label: 'Dokku',
        title: 'launchroom and Dokku, side by side.',
        lead: 'Both are MIT licensed and deploy your apps from git to your own server. Dokku is driven from the command line over SSH. launchroom has a web dashboard, previews per pull request and backups set up from it.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'A web dashboard included',
                text: 'Projects, logs, metrics, backups and servers in one dashboard, free and MIT licensed.',
            },
            {
                title: 'Previews built in',
                text: 'Each pull request gets a preview with its own address and database, removed when it closes.',
            },
            {
                title: 'Backups for every database',
                text: 'Databases and volumes back up to your own S3-compatible bucket once you connect storage.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want a web dashboard for your team',
                    'You want previews per pull request without scripting them',
                    'You want backups, alerts and request analytics set up from one place',
                ],
            },
            {
                title: 'Who Dokku fits',
                points: [
                    'You prefer the command line and `git push` over SSH',
                    'You want a small footprint with no control-plane database',
                    'You want Heroku buildpack compatibility',
                ],
            },
        ],
        comparison: {
            them: 'Dokku',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Your own server'),
                row('Price', lr.price, 'Free. Dokku Pro, a web UI and API, is $999 once'),
                row('Licence', lr.licence, 'MIT. Dokku Pro is commercial'),
                row('Web dashboard', lr.dashboard, 'Command line over SSH. A web UI comes with Dokku Pro'),
                row('Git deploys', lr.git, '`git push` over SSH, and an official GitHub Action'),
                row(
                    'Builds',
                    lr.builds,
                    'Heroku buildpacks, Cloud Native Buildpacks, Nixpacks, Railpack and Dockerfile',
                ),
                row(
                    'Previews per pull request',
                    lr.previews,
                    'Review apps through the GitHub Action. A database per preview is scripted by you',
                ),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Official plugins for Postgres, MySQL, MariaDB, Redis, MongoDB and more, with scheduled backups to S3',
                ),
                row('Web firewall', lr.firewall, 'Not built in'),
                row(
                    'Multiple servers',
                    lr.servers,
                    'One server by default. More through the k3s, Nomad or Kubernetes schedulers',
                ),
            ],
        },
        theyAreBetter: [
            'More than a decade of production use and a large plugin ecosystem',
            'A wide choice of builders with Heroku-compatible conventions',
            'A small footprint with no control-plane database to run',
            'A stable, well-documented CLI',
        ],
        faq: [
            {
                q: 'Can I import my Dokku apps?',
                a: 'There is no Dokku importer. Move each app with the steps in Move apps from another platform. launchroom detects the framework, or builds your Dockerfile when the repository has one.',
            },
            {
                q: 'Can I deploy from the command line?',
                a: 'Yes. The `launchroom` CLI deploys, follows logs and pulls variables into `.env`. Pushes to a connected repository deploy on their own.',
            },
            {
                q: 'Does launchroom run on a small server?',
                a: 'It needs 2 GB of memory at minimum. 4 GB is the recommended start, because the dashboard and the builds run on the same server.',
            },
        ],
        docs: [
            { href: '/docs/reference/cli', label: 'CLI' },
            { href: '/docs/migrate/from-another-platform', label: 'Move apps from another platform' },
            { href: '/docs/getting-started/get-a-server', label: 'Get a server' },
        ],
    },
    {
        slug: 'caprover',
        metaTitle: 'A CapRover alternative: launchroom compared',
        metaDescription:
            'launchroom and CapRover both deploy apps to your own servers from a web dashboard. Compare builds, previews, database backups and multiple servers.',
        label: 'CapRover',
        title: 'launchroom and CapRover, side by side.',
        lead: 'Both run your apps in Docker on your own servers with a web dashboard. launchroom adds managed databases with backups, previews per pull request and builds without a `captain-definition` file.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Builds without a Dockerfile',
                text: 'launchroom detects the framework and builds with Railpack. Your Dockerfile wins when there is one.',
            },
            {
                title: 'Managed databases with backups',
                text: 'Databases back up every day to your own bucket, and each backup is restored once a week to check it.',
            },
            {
                title: 'Imports from CapRover',
                text: 'Projects, apps, one-click databases with their data, variables and domains come across.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want database backups set up from the dashboard',
                    'You want previews per pull request',
                    'You want builds without a `captain-definition` file',
                ],
            },
            {
                title: 'Who CapRover fits',
                points: [
                    'You want a long-running project with a low memory footprint',
                    'You want hundreds of one-click apps',
                    'You run Docker Swarm across several nodes',
                ],
            },
        ],
        comparison: {
            them: 'CapRover',
            rows: [
                row('Where it runs', 'Your own servers', 'Your own server, Ubuntu with 1 GB of memory or more'),
                row('Price', lr.price, 'Free. CapRover Pro adds two-factor sign-in and alerts'),
                row('Licence', lr.licence, 'Apache-2.0'),
                row('Git deploys', lr.git, 'A webhook per app. Repositories need a `captain-definition` file'),
                row('Builds', lr.builds, 'Dockerfile, plus templates for Node, PHP, Django and Ruby'),
                row('Previews per pull request', lr.previews, 'Not built in'),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Databases as one-click apps. The built-in backup covers CapRover’s settings',
                ),
                row('Web firewall', lr.firewall, 'Not built in'),
                row('Request analytics', lr.analytics, 'GoAccess statistics from NGINX logs'),
                row('Multiple servers', lr.servers, 'Docker Swarm nodes joined from the dashboard'),
            ],
        },
        theyAreBetter: [
            'The longest track record in this space, since 2017',
            'Low resource needs, from 1 GB of memory',
            'More than 300 one-click apps',
            'Docker Swarm clustering',
        ],
        faq: [
            {
                q: 'Can I import my CapRover apps?',
                a: 'Yes. launchroom signs in with your dashboard password once, keeps only the session and reads projects, apps, variables, volumes, domains and one-click databases. The CapRover migration guide has every step.',
            },
            {
                q: 'Can I install launchroom on my CapRover server?',
                a: 'Yes. Install with `--side-by-side`. launchroom runs beside CapRover’s swarm and CapRover keeps ports 80 and 443 until you switch.',
            },
            {
                q: 'Does launchroom need wildcard DNS?',
                a: 'No. Without a platform domain, every service gets an sslip.io address with HTTPS. A wildcard record for your own platform domain is optional, and you add custom domains per service.',
            },
        ],
        docs: [
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
            { href: '/docs/databases/backups', label: 'Backups' },
            { href: '/migrate/caprover', label: 'Migrate from CapRover' },
        ],
    },
    {
        slug: 'kamal',
        metaTitle: 'A Kamal alternative with a dashboard: launchroom',
        metaDescription:
            'launchroom and Kamal both deploy containers to your own servers. Compare push deploys, previews, databases with backups and the web dashboard.',
        label: 'Kamal',
        title: 'launchroom and Kamal, side by side.',
        lead: 'Both are MIT licensed and deploy containers to your own servers with zero-downtime switches. Kamal is a CLI you run from your laptop or CI. launchroom runs on your servers with a dashboard, push deploys, previews and managed databases.',
        visual: { kind: 'servers' },
        facts: [
            {
                title: 'Deploys on push',
                text: 'launchroom receives your git host’s webhook and builds on its own build server. No CI job needed.',
            },
            {
                title: 'Databases with backups',
                text: 'Managed databases back up every day to your own bucket. PostgreSQL restores to any second.',
            },
            {
                title: 'Config in the repo if you want it',
                text: 'A `launchroom.json` manages the settings it names. Everything else stays in the dashboard.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want a dashboard your whole team can use',
                    'You want previews per pull request and database backups built in',
                    'You want builds without a Dockerfile',
                ],
            },
            {
                title: 'Who Kamal fits',
                points: [
                    'You want nothing running on your servers besides Docker and your app',
                    'You want all configuration in one file in your repository',
                    'You deploy Rails, where Kamal is the default since Rails 8',
                ],
            },
        ],
        comparison: {
            them: 'Kamal',
            rows: [
                row(
                    'Where it runs',
                    'Your own servers, with the dashboard on one of them',
                    'Any server reachable over SSH. Nothing runs besides Docker and kamal-proxy',
                ),
                row('Price', lr.price, 'Free'),
                row('Licence', lr.licence, 'MIT'),
                row('Web dashboard', lr.dashboard, 'Command line, configured with `config/deploy.yml`'),
                row('Git deploys', lr.git, 'You run `kamal deploy` locally or from CI'),
                row('Builds', lr.builds, 'Dockerfile, or Cloud Native Buildpacks'),
                row('Previews per pull request', lr.previews, 'Not built in'),
                row(
                    'Databases and backups',
                    lr.databases,
                    'Accessories run database containers. Backups are not built in',
                ),
                row(
                    'Zero-downtime deploys',
                    'Apps switch when the new version is healthy. Databases and services with a volume restart briefly',
                    'kamal-proxy switches traffic after a health check. Not for accessories',
                ),
                row('Multiple servers', lr.servers, 'Any number of hosts and roles in one file, over SSH'),
            ],
        },
        theyAreBetter: [
            'Nothing to install or keep running beyond Docker',
            'Run in production by 37signals for HEY and Basecamp, and the default in Rails 8',
            'Flexible server and role layouts across providers from one file',
            'A larger community',
        ],
        faq: [
            {
                q: 'Can I import my Kamal setup?',
                a: 'There is no Kamal importer. Move each app with the steps in Move apps from another platform. If the repository has a Dockerfile, launchroom builds it.',
            },
            {
                q: 'Can I deploy from CI like with Kamal?',
                a: 'Yes. Deploy from CI with the CLI, or wait for checks to pass before a push deploys.',
            },
            {
                q: 'Does launchroom need SSH access to my servers?',
                a: 'No. launchroomd on each server connects out to the dashboard. The dashboard never logs in over SSH.',
            },
        ],
        docs: [
            { href: '/docs/projects/deploy-from-ci', label: 'Deploy from CI' },
            { href: '/docs/config-as-code', label: 'launchroom.json' },
            { href: '/docs/how-it-works/architecture', label: 'How launchroom works' },
        ],
    },
    {
        slug: 'easypanel',
        metaTitle: 'An open-source Easypanel alternative: launchroom',
        metaDescription:
            'launchroom and Easypanel both deploy apps and databases to your own server from a web dashboard. Compare licences, previews, backups and servers.',
        label: 'Easypanel',
        title: 'launchroom and Easypanel, side by side.',
        lead: 'Both deploy apps and databases to your own server from a web dashboard. launchroom is open source under the MIT licence with every feature free, and adds previews per pull request and a web firewall.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Open source, every feature free',
                text: 'Backups, teams, multiple servers and previews are part of the MIT-licensed release. There is no paid edition.',
            },
            {
                title: 'Previews per pull request',
                text: 'Each pull request gets its own address and database, removed when it closes.',
            },
            {
                title: 'Install beside Easypanel',
                text: 'Install with `--side-by-side` and Easypanel keeps serving until you switch ports 80 and 443.',
            },
        ],
        sections: [
            {
                title: 'Who launchroom fits',
                points: [
                    'You want an open-source panel with no licence per server',
                    'You want previews per pull request',
                    'You want several servers, including machines at home',
                ],
            },
            {
                title: 'Who Easypanel fits',
                points: [
                    'You want a commercial product with hundreds of one-click templates',
                    'You want white-labeling, Cloudflare Tunnel or GPU support',
                    'You want one-click installs from cloud marketplaces',
                ],
            },
        ],
        comparison: {
            them: 'Easypanel',
            note: PRICE_NOTE,
            rows: [
                row('Where it runs', 'Your own servers', 'Your own server, Ubuntu with 2 GB of memory or more'),
                row(
                    'Price',
                    lr.price,
                    'Free for up to 3 projects. Paid plans from $14.90 per server a month, or $10.90 billed yearly',
                ),
                row('Licence', lr.licence, 'Proprietary, with a free plan'),
                row('Builds', lr.builds, 'Railpack, Cloud Native Buildpacks, Nixpacks and Dockerfile'),
                row('Previews per pull request', lr.previews, 'Not built in'),
                row(
                    'Databases and backups',
                    lr.databases,
                    'PostgreSQL, MySQL, MariaDB, MongoDB and Redis. Scheduled backups on paid plans',
                ),
                row('Web firewall', lr.firewall, 'Not built in'),
                row('Vulnerability checks', lr.vulns, 'On-demand scans of service images'),
                row('Multiple servers', lr.servers, 'Docker Swarm workers, in alpha on the Business plan'),
            ],
        },
        theyAreBetter: [
            'A polished commercial product with about 750 one-click services',
            'White-labeling, Cloudflare Tunnel and GPU support',
            'One-click installs on cloud marketplaces such as DigitalOcean, AWS and Vultr',
            'A large user base',
        ],
        faq: [
            {
                q: 'Can I import my Easypanel projects?',
                a: 'There is no Easypanel importer. Install launchroom beside Easypanel and move each app with the steps in Move apps from another platform.',
            },
            {
                q: 'Can launchroom run on the same server?',
                a: 'Yes, with `--side-by-side`. launchroom runs beside Easypanel’s swarm without joining it. Running beside Easypanel hasn’t been tested yet, so check the proxy’s service name with `docker service ls` before you switch.',
            },
            {
                q: 'Is there a limit on projects?',
                a: 'No. launchroom has no plans or licence keys. Your server’s memory and disk are the limit.',
            },
        ],
        docs: [
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
            { href: '/docs/migrate/from-another-platform', label: 'Move apps from another platform' },
            { href: '/docs/servers/home-machines', label: 'Home machines' },
        ],
    },
];
