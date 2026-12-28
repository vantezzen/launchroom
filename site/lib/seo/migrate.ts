import type { SeoPage } from './types';

/**
 * "Migrate from X" pages (docs/21 §8). Facts come from the import docs
 * (content/docs/migrate/*) and docs/25. Only claim what the importer does.
 */
export const migratePages: SeoPage[] = [
    {
        slug: 'heroku',
        metaTitle: 'Migrate from Heroku to your own server',
        metaDescription:
            'Import Heroku pipelines, dynos, config vars, Postgres data and domains into launchroom on your own server. Heroku keeps serving until you switch DNS.',
        label: 'From Heroku',
        title: 'Move your Heroku apps to your own server.',
        lead: 'launchroom reads your Heroku pipelines with a read-only authorization and rebuilds them on your server: apps, workers, config vars, Postgres with its data and custom domains. Heroku keeps serving until you switch DNS.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Pipelines become projects',
                text: 'The production app becomes production, staging and development apps become their own environments.',
            },
            {
                title: 'Postgres comes with its data',
                text: 'Heroku Postgres is copied by its connection URL into a managed PostgreSQL database.',
            },
            {
                title: 'Nothing changes at Heroku',
                text: 'launchroom only reads. Your apps keep running on Heroku until each domain points at your server.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'The `web` process becomes an app with the same number of replicas and its custom domains',
                    'Other process types become workers named `<app>-<type>`',
                    'The release phase becomes a release command that runs before each deploy',
                    'Config vars come with their values. Variables an add-on attached become references to the new database',
                    'Heroku Postgres becomes a managed PostgreSQL database, with its data',
                    'Heroku Key-Value Store comes across as a Redis-compatible database that starts empty',
                    'Apps built with official buildpacks use launchroom’s framework detection. Container-stack apps build the Dockerfile from `heroku.yml`',
                    'Review app config vars become the values for preview environments',
                ],
            },
            {
                title: 'What stays at Heroku',
                body: [
                    'Add-ons other than Postgres and Key-Value Store keep running at their provider. Their config vars are copied, so your apps still reach them.',
                ],
                points: [
                    'Dyno sizes, log drains and Private Space peering',
                    'Heroku Scheduler jobs, because the Heroku API doesn’t expose them. launchroom asks you for each job’s schedule, or you keep it at Heroku',
                    'Review apps. launchroom creates a preview with its own database for every pull request instead',
                ],
            },
            {
                title: 'What you get on your own server',
                points: [
                    'Every push deploys, with health checks before traffic moves and one-click rollback',
                    'A preview for every pull request, with its own address and database',
                    'Daily database backups to your own S3 storage, and point-in-time recovery for Postgres when you turn it on',
                    'Logs, metrics, request analytics and alerts without an add-on',
                    'A web firewall in front of every public app',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a read-only authorization at Heroku',
                    body: 'Use the scope `read-protected`, because plain `read` hides config vars. In the dashboard, open New project and choose Another platform, then paste the token.',
                    code: 'heroku authorizations:create --scope read-protected --description launchroom',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as the repository of an app or a Scheduler job’s schedule. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Heroku still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch DNS',
                    body: 'Put the Heroku app in maintenance mode, run Copy latest data, then point the domain at your server. launchroom watches DNS and tells you when it serves the domain.',
                    code: 'heroku maintenance:on --app <app>\nheroku ps:scale worker=0 --app <app>',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on Heroku?',
                a: 'No. launchroom reads with the authorization and never stops, changes or deletes anything at Heroku. Revoke the authorization when the move is done.',
            },
            {
                q: 'What about databases in a Private Space or Shield?',
                a: 'launchroom can’t reach them directly. Capture a backup with `heroku pg:backups:capture`, then paste the link from `heroku pg:backups:url` or upload the downloaded file.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source heroku --token-stdin --everything --yes < token.txt`. Add `--team` to read one Heroku team.',
            },
            {
                q: 'Has the Heroku importer been tested against a live account?',
                a: 'It is built and tested against the documented shapes of the Heroku API, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
            {
                q: 'How big a server do I need?',
                a: 'One VPS runs the dashboard, the builds and your apps. 4 GB of memory covers a few small apps with a database. Builds can also move to a second machine, including one at home.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#heroku', label: 'Heroku details' },
            { href: '/docs/getting-started/install', label: 'Install launchroom' },
        ],
    },
    {
        slug: 'vercel',
        metaTitle: 'Migrate from Vercel to your own server',
        metaDescription:
            'Import Vercel projects, environment variables, cron jobs, Marketplace Postgres data and domains into launchroom on your own server.',
        label: 'From Vercel',
        title: 'Move your Vercel projects to your own server.',
        lead: 'launchroom reads your Vercel projects with an access token and rebuilds them on your server: server framework projects as apps, static projects as static sites, environment variables, cron jobs, Marketplace Postgres with its data and custom domains. Vercel keeps serving until you switch DNS.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Next.js runs as a server',
                text: 'A Next.js project becomes an app that runs with `next start`. Remix, Nuxt, SvelteKit and Astro with functions become apps too.',
            },
            {
                title: 'Postgres comes with its data',
                text: 'Marketplace Postgres at Neon, Supabase, Prisma, Nile and Aiven is copied by its direct connection URL into a managed PostgreSQL database.',
            },
            {
                title: 'Nothing changes at Vercel',
                text: 'launchroom only reads. Your projects keep running on Vercel until each domain points at your server.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Projects with a server framework become apps. For SvelteKit, Astro and SolidStart, the review says which adapter to use',
                    'Static projects and projects without functions become static sites',
                    'Build settings from the project and `vercel.json`: repository, production branch, root directory, install and build commands. The Node.js version comes from `engines` in `package.json` or from `.nvmrc`',
                    'Cron jobs become cron jobs that request a path on the same schedule. When the project sets `CRON_SECRET`, each request carries `Authorization: Bearer <CRON_SECRET>`, as on Vercel',
                    'Production values are copied. A preview value that differs from production’s becomes a preview variable',
                    'Custom environments become persistent environments with their branch, values and databases',
                    'Marketplace Postgres becomes a managed PostgreSQL database with its data, and the variables that held the old connection string point at it',
                    'Custom domains with their redirects. `*.vercel.app` addresses are dropped',
                    'Public Vercel Blob files are copied into a Bucket service when the project’s database comes along',
                ],
            },
            {
                title: 'What stays at Vercel',
                body: [
                    'launchroom runs apps as servers and doesn’t run serverless functions. A project that only serves Vercel Functions, or a static site with functions in `api/`, can’t be imported, and the review names the reason.',
                ],
                points: [
                    'Edge Middleware on a static site',
                    'Private Blob files and Edge Config contents. Their variables are copied, so the app keeps reaching them on Vercel',
                    'Values for one Git branch, branch domains and values set only for Development',
                    'Redirects, rewrites and headers for single paths, as launchroom has no redirects, rewrites or headers per path',
                    'Upstash Redis data. The database starts empty, like every Redis',
                ],
            },
            {
                title: 'What you get on your own server',
                points: [
                    'Every push deploys, with health checks before traffic moves and one-click rollback',
                    'A preview for every pull request, with its own address and database',
                    'Daily database backups to your own S3 storage, and point-in-time recovery for Postgres when you turn it on',
                    'Logs, metrics, request analytics and alerts in the dashboard',
                    'A web firewall in front of every public app',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create an access token at Vercel',
                    body: 'Open Account Settings → Tokens and create a token scoped to Full Account or to one team. A token for a single project is refused. In the dashboard, open New project and choose Another platform, then paste the token.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a Sensitive value Vercel doesn’t hand out. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Vercel still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch DNS',
                    body: 'Stop writes at the source, run Copy latest data, then point the domain at your server. When Vercel hosts the domain’s DNS, change the records there. launchroom watches DNS and tells you when it serves the domain.',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on Vercel?',
                a: 'No. Vercel tokens can’t be limited to reading, but launchroom only reads projects, their latest production deployment, environment variables, domains, DNS records and Marketplace connection strings. Delete the token when the move is done.',
            },
            {
                q: 'What happens to Sensitive environment variables?',
                a: 'Vercel never hands them out. launchroom lists each one and asks you to paste it or leave it empty. For a database whose connection string is Sensitive, make a dump with `pg_dump` at its provider and upload it on the run page.',
            },
            {
                q: 'Does Next.js keep its ISR and image cache?',
                a: 'Next.js keeps its ISR and image cache inside the container, and the review notes it.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source vercel --token-stdin --everything --yes < token.txt`. Add `--team` with a team slug to read one Vercel team.',
            },
            {
                q: 'Has the Vercel importer been tested against a live account?',
                a: 'It is built and tested against the documented shapes of the Vercel API, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#vercel', label: 'Vercel details' },
            { href: '/docs/getting-started/install', label: 'Install launchroom' },
        ],
        related: ['heroku', 'railway', 'netlify', 'render', 'fly', 'supabase'],
    },
    {
        slug: 'railway',
        metaTitle: 'Migrate from Railway to your own server',
        metaDescription:
            'Import Railway services, variables and references, databases with their data, Storage Buckets and domains into launchroom on your own server.',
        label: 'From Railway',
        title: 'Move your Railway projects to your own server.',
        lead: 'launchroom reads your Railway projects with an account or team token and rebuilds them on your server: services, cron schedules, variables with their references, databases with their data, Storage Buckets and custom domains. Railway keeps serving until you switch DNS.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'References stay references',
                text: '`${{Postgres.DATABASE_URL}}` and `${{shared.API_KEY}}` become launchroom references to the imported service or shared variable.',
            },
            {
                title: 'Databases come with their data',
                text: 'PostgreSQL with PostGIS and pgvector, MySQL, MariaDB and MongoDB are copied through the database’s TCP proxy.',
            },
            {
                title: 'Nothing changes at Railway',
                text: 'launchroom only reads. Your services keep running on Railway until each domain points at your server.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Services from a GitHub repository or an image, with their build and start commands, health check, replicas, volumes and domains',
                    'Services with a cron schedule become cron jobs',
                    'Variables with their values. `RAILWAY_*` variables are dropped, as launchroom sets its own',
                    'PostgreSQL, MySQL, MariaDB and MongoDB with their data. Redis, Valkey and ClickHouse start empty',
                    'Storage Buckets become a Bucket service, and launchroom copies the files with the bucket’s keys once the project runs',
                    'Lasting environments such as staging become persistent environments',
                    'Custom domains. `*.up.railway.app` addresses are dropped',
                ],
            },
            {
                title: 'What stays at Railway',
                points: [
                    'Services deployed with `railway up`, without a repository or image',
                    'Pull request environments. launchroom creates a preview for every pull request instead',
                    'Volume contents. Volumes are created empty, and you upload their files',
                    'References without a launchroom counterpart, such as the TCP proxy variables, keep the value Railway shows, with a warning',
                ],
            },
            {
                title: 'What you get on your own server',
                points: [
                    'Every push deploys, with health checks before traffic moves and one-click rollback',
                    'A preview for every pull request, with its own address and database',
                    'Daily database backups to your own S3 storage, and point-in-time recovery for Postgres when you turn it on',
                    'Logs, metrics, request analytics and alerts in the dashboard',
                    'A web firewall in front of every public app',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a token at Railway',
                    body: 'Open Account Settings → Tokens and choose Create token. Leave the workspace unselected for an account token that reaches every team, or select one team. Project tokens are refused. In the dashboard, open New project and choose Another platform, then paste the token.',
                },
                {
                    title: 'Turn on public networking for your databases',
                    body: 'launchroom copies a database through its TCP proxy. Turn it on under Settings → Networking of the database service. You can also do this when the import asks, then choose Check again.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a sealed variable. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Railway still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch DNS',
                    body: 'Stop writes at Railway, run Copy latest data, then point the domain at your server. launchroom watches DNS and tells you when it serves the domain. Turn public networking off again afterwards.',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on Railway?',
                a: 'No. Railway tokens can’t be limited to reading, but launchroom only reads with it and never stops, changes or deletes anything at Railway. Delete the token when the move is done.',
            },
            {
                q: 'What happens to sealed variables?',
                a: 'Railway’s API never returns them. launchroom lists each one and asks you to paste its value.',
            },
            {
                q: 'My account has many projects. Will Railway’s rate limit stop the import?',
                a: 'Railway limits API requests per hour, 100 on the free plan. When the limit runs out, reading pauses and continues by itself once Railway allows more requests. You can close the page in the meantime.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source railway --token-stdin --everything --yes < token.txt`.',
            },
            {
                q: 'Has the Railway importer been tested against a live account?',
                a: 'It is built and tested against the documented shapes of the Railway API, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#railway', label: 'Railway details' },
            { href: '/docs/getting-started/install', label: 'Install launchroom' },
        ],
        related: ['heroku', 'vercel', 'render', 'fly', 'netlify', 'supabase'],
    },
    {
        slug: 'coolify',
        metaTitle: 'Migrate from Coolify to launchroom',
        metaDescription:
            'Import Coolify v4 apps, Compose services, databases with their data, shared variables and domains into launchroom, on a new server or the same one.',
        label: 'From Coolify',
        title: 'Move your Coolify projects to launchroom.',
        lead: 'launchroom reads Coolify v4 through its API with a read token and rebuilds your apps, Compose services, databases with their data, variables and domains. Install it on a new server, or on the server Coolify runs on. Coolify keeps serving until you switch.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Read access only',
                text: 'The token needs the `read` and `read:sensitive` permissions. launchroom needs no write or root permission.',
            },
            {
                title: 'Same server or a new one',
                text: 'Install launchroom beside Coolify and switch ports 80 and 443 over at the end, or use a new server and switch DNS per domain.',
            },
            {
                title: 'Compose services keep their passwords',
                text: '`SERVICE_FQDN_*` and `SERVICE_URL_*` are replaced by the imported domains. Generated passwords are kept, so they still match the data.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Apps and services with their build settings and domains',
                    'Compose services, with their domain variables pointing at the imported domains',
                    'PostgreSQL, MySQL, MariaDB and MongoDB databases with their data. Redis, KeyDB, Dragonfly and ClickHouse start empty',
                    'Project and environment shared variables become shared variables. Team and server shared variables are copied as values, with a warning',
                    'Staging environments become persistent environments',
                ],
            },
            {
                title: 'How launchroom reaches Coolify',
                body: [
                    'launchroom reads Coolify through its API at the address you open Coolify at. Coolify’s API is off by default: turn on API Access under Settings → Advanced. If the Allowed IPs list there has entries, add the address launchroom’s dashboard connects from.',
                    'A public database is copied through its public port. A database that isn’t public is copied from its newest successful backup in S3. When Coolify runs on the same server as launchroom and you allow reading the server, databases are copied on the server itself, without opening a port.',
                ],
            },
            {
                title: 'What stays in Coolify',
                points: [
                    'Basic auth, custom Docker run options, GPUs and post-deployment commands',
                    'File storages of Compose services',
                    'Locked variables, which Coolify’s API never returns. launchroom asks you to paste each one',
                    'Databases defined inside a Compose service. Upload a dump of each, or start it empty',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom',
                    body: 'On a new server, run the install command. To use the server Coolify runs on, install with `--side-by-side` and a domain for the dashboard instead.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Turn on API access and create a token',
                    body: 'In Coolify, turn on API Access under Settings → Advanced. Sign in as an owner or admin of the team, open Keys & Tokens → API tokens and create a token with `read` and `read:sensitive`. In the dashboard, open New project and choose Another platform, then paste the whole token and the Coolify address.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a locked variable or a database it can’t reach. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Coolify still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch',
                    body: 'Stop writes in Coolify and run Copy latest data. On a new server, point each domain at it. On the same server, stop Coolify’s proxy under Servers → your server → Proxy and select Switch now.',
                },
            ],
        },
        faq: [
            {
                q: 'Can launchroom run on the same server as Coolify?',
                a: 'Yes. Install with `--side-by-side`. Coolify keeps ports 80 and 443 until you stop its proxy and select Switch now, which moves every domain on the server at once. The Coolify panel keeps working on port 8000, and Switch back is available for seven days.',
            },
            {
                q: 'Does the import change anything in Coolify?',
                a: 'No. launchroom only reads. Delete the API token afterwards, and turn API Access off again if you turned it on for the import.',
            },
            {
                q: 'I have several Coolify teams. How do I import them?',
                a: 'A token reads only the team that was selected when you created it. Each team needs its own token and its own import.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source coolify --url https://coolify.example.com --token-stdin --everything --yes < token.txt`.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#coolify', label: 'Coolify details' },
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
        ],
        related: ['dokploy', 'caprover', 'portainer', 'docker-host', 'same-server'],
    },
    {
        slug: 'dokploy',
        metaTitle: 'Migrate from Dokploy to launchroom',
        metaDescription:
            'Import Dokploy apps, Compose stacks, databases with their data, variables, domains and cron jobs into launchroom, on a new server or the same one.',
        label: 'From Dokploy',
        title: 'Move your Dokploy projects to launchroom.',
        lead: 'launchroom reads Dokploy through its API with an API key and rebuilds your apps, Compose stacks, databases with their data, variables, domains and scheduled jobs. Install it on a new server, or on the server Dokploy runs on. Dokploy keeps serving until you switch.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Apps, stacks and databases',
                text: 'Apps from git or an image, Compose stacks written in Dokploy and databases with their users come across together.',
            },
            {
                title: 'Same server or a new one',
                text: 'Install launchroom beside Dokploy and switch ports 80 and 443 over at the end, or use a new server and switch DNS per domain.',
            },
            {
                title: 'Nothing changes in Dokploy',
                text: 'launchroom only reads. Your apps keep running in Dokploy until you switch.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Apps from git or an image, with their build settings, domains, mounts and scheduled jobs',
                    'Compose stacks written in Dokploy, with their `.env`',
                    'PostgreSQL, MySQL, MariaDB and MongoDB databases with their users and data. Redis starts empty',
                    'Project and environment variables become shared variables',
                    'Domains with the to-www and to-non-www redirect presets',
                    'Staging environments become persistent environments',
                    'Apps that share one database server land in one project, with each logical database in one database service',
                ],
            },
            {
                title: 'How launchroom reaches Dokploy',
                body: [
                    'launchroom reads Dokploy through its API at the address you open Dokploy at. Enter the final address your browser shows after any redirect.',
                    'Each database is copied through its external port when it has one, else from the newest unencrypted dump in its S3 backup destination. When Dokploy runs on one of your launchroom servers and you allow reading that server, databases are copied on the server itself, without a port or a backup, and volumes can be copied there too.',
                ],
            },
            {
                title: 'What stays in Dokploy',
                points: [
                    'Compose stacks whose file lives in git, and Swarm stacks',
                    'Custom middlewares, forward auth, custom certificates and path rewrites',
                    'Schedules that run on the Dokploy server itself, outside an app or stack',
                    'Variables from a vault provider. launchroom asks you to paste each one',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom',
                    body: 'On a new server, run the install command. To use the server Dokploy runs on, install with `--side-by-side` and a domain for the dashboard instead.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Generate an API key in Dokploy',
                    body: 'Sign in as an owner or admin, open Settings → Profile → API/CLI and choose Generate API key. In the dashboard, open New project and choose Another platform, then paste the key and the Dokploy address.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a database it can’t reach. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Dokploy still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch',
                    body: 'Stop writes in Dokploy and run Copy latest data. On a new server, point each domain at it. On the same server, stop Dokploy’s proxy and select Switch now.',
                    code: 'docker update --restart=no dokploy-traefik && docker stop dokploy-traefik',
                },
            ],
        },
        faq: [
            {
                q: 'Can launchroom run on the same server as Dokploy?',
                a: 'Yes. Install with `--side-by-side`. Dokploy keeps ports 80 and 443 until you stop its proxy and select Switch now, which moves every domain on the server at once. The Dokploy panel keeps working on port 3000, and Switch back is available for seven days.',
            },
            {
                q: 'Dokploy rejects the key partway through the import. Why?',
                a: 'A key created through Dokploy’s own API (`user.createApiKey`) is limited to 10 requests a day unless you pass `rateLimitEnabled: false`. Generate a key on the API/CLI page instead and connect again.',
            },
            {
                q: 'How does a database without an external port or backup come across?',
                a: 'The import asks you: give it an external port under External credentials and choose Check again, upload a dump, or start it empty. Databases inside a Compose stack need a dump or start empty.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source dokploy --url https://dokploy.example.com --token-stdin --everything --yes < token.txt`.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#dokploy', label: 'Dokploy details' },
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
        ],
        related: ['coolify', 'caprover', 'portainer', 'docker-host', 'same-server'],
    },
    {
        slug: 'render',
        metaTitle: 'Migrate from Render to your own server',
        metaDescription:
            'Import Render services, environment groups, secret files, render.yaml, Postgres data and domains into launchroom on your own server.',
        label: 'From Render',
        title: 'Move your Render services to your own server.',
        lead: 'launchroom reads your Render workspaces with a read-only API key and rebuilds them on your server: services, workers, cron jobs, static sites, environment groups, secret files, Postgres with its data and custom domains. Render keeps serving until you switch DNS.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'A read-only key',
                text: 'Pick Read only when Render offers it. launchroom needs nothing more.',
            },
            {
                title: '`render.yaml` is read',
                text: '`fromDatabase` and `fromService` values become references, and `previewValue` becomes a preview value.',
            },
            {
                title: 'Postgres comes with its data',
                text: 'Render Postgres is copied by its external connection URL into a managed PostgreSQL database.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Projects and environments. The production environment stays production, the others become persistent environments',
                    'Web and private services become apps, background workers become workers, cron jobs keep their schedule and static sites stay static sites',
                    'Native runtimes keep their build and start commands, Docker services build their Dockerfile and image services run their image',
                    'The pre-deploy command becomes the release command, and instance counts become replicas',
                    'Environment groups become shared variables, with references from each linked service',
                    'Secret files land at `/etc/secrets/<name>`, the same path as on Render',
                    'Render Postgres with its data. Key Value becomes Valkey and starts empty',
                    'Custom domains. `*.onrender.com` addresses are dropped',
                ],
            },
            {
                title: 'What stays at Render',
                points: [
                    'Disk contents. Disks become volumes of the same size, created empty, and you upload their files',
                    'Secret files over 64 KiB or that aren’t text',
                    'Redirect and rewrite rules and response headers of static sites',
                    'Previews and suspended services. launchroom creates a preview for every pull request instead',
                    'Read replicas',
                ],
            },
            {
                title: 'What you get on your own server',
                points: [
                    'Every push deploys, with health checks before traffic moves and one-click rollback',
                    'A preview for every pull request, with its own address and database',
                    'Daily database backups to your own S3 storage, and point-in-time recovery for Postgres when you turn it on',
                    'Logs, metrics, request analytics and alerts in the dashboard',
                    'A web firewall in front of every public app',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create an API key at Render',
                    body: 'Open Account Settings → API Keys and choose Create API Key, with Read only when Render offers it. In the dashboard, open New project and choose Another platform, then paste the key.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a Postgres database behind an IP allow list. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Render still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch DNS',
                    body: 'Stop writes at Render, run Copy latest data, then point the domain at your server. launchroom watches DNS and tells you when it serves the domain.',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on Render?',
                a: 'No. launchroom only reads, and the key can be read only. Delete it under Account Settings → API Keys when the move is done.',
            },
            {
                q: 'My Postgres database has an IP allow list. What do I do?',
                a: 'In Render, open the database, go to Networking → Access Control and add the public IP address of the launchroom server that gets it, then choose Check again. Remove the address when the move is done. You can also upload a dump or start empty.',
            },
            {
                q: 'Can I import only one workspace?',
                a: 'Yes. Enter its ID under Workspace. It starts with `tea-` and is in Workspace Settings. On the command line, run `launchroom import --source render --team <workspace id> --token-stdin --everything --yes < token.txt`.',
            },
            {
                q: 'Has the Render importer been tested against a live account?',
                a: 'It is built and tested against the documented shapes of the Render API, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#render', label: 'Render details' },
            { href: '/docs/getting-started/install', label: 'Install launchroom' },
        ],
        related: ['heroku', 'railway', 'vercel', 'fly', 'netlify', 'supabase'],
    },
    {
        slug: 'netlify',
        metaTitle: 'Migrate from Netlify to your own server',
        metaDescription:
            'Import Netlify sites, build settings, environment variables, Netlify Database data and domains into launchroom on your own server.',
        label: 'From Netlify',
        title: 'Move your Netlify sites to your own server.',
        lead: 'launchroom reads your Netlify sites with a personal access token and rebuilds them on your server: server-rendered sites as apps, the rest as static sites, build settings, variables by deploy context, Netlify Database with its data and custom domains. Netlify keeps serving until you switch DNS.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Server-rendered sites become apps',
                text: 'Next.js, Remix and Nuxt sites, and Astro, SvelteKit or Gatsby sites with their server function, run as apps. The review says which adapter to use.',
            },
            {
                title: 'Netlify Database comes with its data',
                text: 'It is copied by its owner connection, and `NETLIFY_DB_URL` points at the imported database.',
            },
            {
                title: 'Nothing changes at Netlify',
                text: 'launchroom only reads. Your sites keep running on Netlify until each domain points at your server.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Sites with a server framework become apps. Every other site becomes a static site',
                    'Build settings from the site and `netlify.toml`: repository, branch, base directory and build command',
                    'Production values are copied. A Deploy Previews value that differs becomes a preview variable. Team shared variables become shared variables',
                    'Netlify Database and Postgres at Neon, Supabase and other providers become managed PostgreSQL databases with their data. Redis starts empty',
                    'The custom domain and its aliases, with `www` redirecting to it. Whole-domain redirects carry over. `*.netlify.app` addresses are dropped',
                    'The single-page fallback (`/* /index.html 200`) needs nothing on launchroom',
                ],
            },
            {
                title: 'What stays at Netlify',
                body: [
                    'launchroom runs apps as servers and doesn’t run serverless functions. A static site with Netlify Functions or Edge Functions can’t be imported, and scheduled functions are listed as cron jobs that can’t be imported.',
                ],
                points: [
                    'Forms. The site imports, but its forms stop collecting submissions, and Netlify doesn’t export past ones',
                    'Identity users, Blobs contents and build plugins',
                    'Branch deploy values and values set only for local development',
                    'Redirects, rewrites, proxies and headers for single paths. A `Basic-Auth` header in `_headers` is dropped',
                ],
            },
            {
                title: 'What you get on your own server',
                points: [
                    'Every push deploys, with health checks before traffic moves and one-click rollback',
                    'A preview for every pull request, with its own address and database',
                    'Daily database backups to your own S3 storage, and point-in-time recovery for Postgres when you turn it on',
                    'Logs, metrics, request analytics and alerts in the dashboard',
                    'A web firewall in front of every public app',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a personal access token at Netlify',
                    body: 'Open User settings → Applications → Personal access tokens and choose New access token. Create it as a team owner to copy a Netlify Database. In the dashboard, open New project and choose Another platform, then paste the token.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a secret value Netlify doesn’t hand out. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while Netlify still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch DNS',
                    body: 'Stop writes at the source, run Copy latest data, then point the domain at your server. When Netlify hosts the domain’s DNS, change the records there. launchroom watches DNS and tells you when it serves the domain.',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on Netlify?',
                a: 'No. Netlify tokens can’t be limited to reading, but launchroom only reads sites, deploys, build settings, variables, domains, DNS records and the Netlify Database connection. Delete the token when the move is done.',
            },
            {
                q: 'What happens to secret values?',
                a: 'Netlify only hands out a secret value for local development. launchroom lists each secret and asks you to paste it or leave it empty.',
            },
            {
                q: 'My token belongs to a team member, not an owner. Can it copy the database?',
                a: 'A member’s token only reaches the read-only connection. Create the token as an owner and reconnect, upload a dump of the database, or start it empty.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source netlify --token-stdin --everything --yes < token.txt`. Add `--team` with a team slug to read one Netlify team.',
            },
            {
                q: 'Has the Netlify importer been tested against a live account?',
                a: 'It is built and tested against the documented shapes of the Netlify API, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#netlify', label: 'Netlify details' },
            { href: '/docs/getting-started/install', label: 'Install launchroom' },
        ],
        related: ['vercel', 'heroku', 'railway', 'render', 'fly', 'supabase'],
    },
    {
        slug: 'fly',
        metaTitle: 'Migrate from Fly.io to your own server',
        metaDescription:
            'Import Fly.io apps, process groups, scheduled Machines, volumes, domains and Postgres into launchroom on your own server with a read-only token.',
        label: 'From Fly.io',
        title: 'Move your Fly.io apps to your own server.',
        lead: 'launchroom reads one Fly.io organization through the Machines API with a read-only token and rebuilds its apps on your server: process groups, scheduled Machines, environment values, volumes, custom domains and Postgres. Fly.io keeps serving until you switch DNS.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'A read-only token',
                text: 'Create it with `fly tokens create readonly`. launchroom only reads with it.',
            },
            {
                title: 'Process groups stay apart',
                text: 'The group that serves HTTP becomes the app, and the other groups become workers.',
            },
            {
                title: 'Postgres comes as a dump',
                text: 'Fly databases live on a private network, so you dump them through `fly proxy` and upload the file.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Apps and process groups, with start commands, the internal port, the health check and the number of Machines',
                    'Scheduled Machines become cron jobs. A `daily` Machine runs at midnight UTC',
                    'Environment values from `[env]`',
                    'Volumes, created empty. You upload their files after the import',
                    'Custom domains from the app’s certificates. launchroom issues its own certificates',
                    'Fly Postgres apps and Managed Postgres clusters become managed PostgreSQL databases',
                    'After you pick the repository, `fly.toml` for the Dockerfile, process commands, the release command and the health check',
                ],
            },
            {
                title: 'What stays at Fly.io',
                points: [
                    'Volume contents',
                    'Upstash Redis and Tigris',
                    'Multi-region placement',
                    'Wildcard and uploaded certificates. The review lists them',
                ],
            },
            {
                title: 'What you get on your own server',
                points: [
                    'Every push deploys, with health checks before traffic moves and one-click rollback',
                    'A preview for every pull request, with its own address and database',
                    'Daily database backups to your own S3 storage, and point-in-time recovery for Postgres when you turn it on',
                    'Logs, metrics, request analytics and alerts in the dashboard',
                    'A web firewall in front of every public app',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create a read-only token',
                    body: 'In the dashboard, open New project and choose Another platform. Paste the whole token, including `FlyV1` at the start, and enter the organization’s slug. Leave it empty for your personal organization.',
                    code: 'fly tokens create readonly --org <your-org>',
                },
                {
                    title: 'Review the plan and answer what needs you',
                    body: 'Fly doesn’t record where an app’s code lives or hand out secret values, so launchroom asks you to pick each repository and paste each secret. Then it creates the projects and deploys.',
                },
                {
                    title: 'Upload a dump of each database',
                    body: 'Open the database on your computer with `fly mpg proxy` for Managed Postgres, or with `fly proxy` for a Fly Postgres app. In a second terminal, run `pg_dump -Fc` against the local port and upload the file on the run page.',
                    code: 'fly proxy 5432 -a <postgres-app>',
                },
                {
                    title: 'Check each app and switch DNS',
                    body: 'Every app first runs on a launchroom address while Fly.io still serves your domains. Point each domain at your server when it works there. launchroom watches DNS and tells you when it serves the domain.',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on Fly.io?',
                a: 'No. The token is read-only. Revoke it when the move is done with `fly tokens list` and `fly tokens revoke <id>`.',
            },
            {
                q: 'Why do I paste my secrets?',
                a: 'Fly never hands out secret values, also not to a read-only token. launchroom lists each secret by name. `DATABASE_URL` of an app attached to Managed Postgres points at the imported database without pasting.',
            },
            {
                q: 'Can I import several organizations?',
                a: 'One organization per import. Run another import for each further organization.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source fly --token-stdin --everything --yes < token.txt`.',
            },
            {
                q: 'Has the Fly.io importer been tested against a live account?',
                a: 'It is built and tested against the documented shapes of the Fly.io API, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#fly', label: 'Fly.io details' },
            { href: '/docs/migrate/from-another-platform#fly-database-data', label: 'Copy a Fly.io database' },
        ],
        related: ['heroku', 'railway', 'render', 'vercel', 'netlify', 'supabase'],
    },
    {
        slug: 'supabase',
        metaTitle: 'Migrate from Supabase Cloud to your own server',
        metaDescription:
            'Move Supabase Cloud projects to your own server: database with users and passwords, keys, Auth and API settings, and Storage files.',
        label: 'From Supabase',
        title: 'Move your Supabase projects to your own server.',
        lead: 'launchroom moves each Supabase Cloud project into its own Supabase template on your server: the database with your tables, sign-in users and storage records, the project’s keys, Auth and API settings, and the files in Storage.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'Gateway', subtitle: 'API and custom domain', kind: 'app', note: 'Public at your domain' },
                { name: 'Studio', subtitle: 'Supabase Studio', kind: 'image' },
                { name: 'Auth', subtitle: 'Sign-in and users', kind: 'image' },
                { name: 'REST API', subtitle: 'Data API', kind: 'image' },
                { name: 'Realtime', subtitle: 'Supabase Realtime', kind: 'image' },
                { name: 'Storage', subtitle: 'Files', kind: 'image' },
                { name: 'Postgres', subtitle: 'Your tables and users', kind: 'database' },
            ],
        },
        facts: [
            {
                title: 'Users keep their passwords',
                text: '`auth.users` comes across with its password hashes, so everyone signs in with the password they have.',
            },
            {
                title: 'Keys can stay the same',
                text: 'When the token can read the JWT secret and the project still has legacy API keys, the `anon` and `service_role` keys are kept.',
            },
            {
                title: 'A temporary read-only login',
                text: 'launchroom copies the database with a temporary read-only login, the same one `supabase db dump` uses. Nothing in your database changes.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Each project becomes a launchroom project with the gateway, Studio, Auth, the REST API, Realtime, Storage and Postgres',
                    'Roles without passwords, schemas, tables, functions, row level security policies, triggers on `auth.users`, Storage policies and the data',
                    'Auth settings: site URL, redirect URLs, sign-ups, email confirmation, token lifetime, password length, SMTP server and sign-in providers with their client IDs',
                    'API settings: exposed schemas, extra search path and row limit',
                    'A custom domain in front of the API moves to the gateway',
                    'Files in Storage, with an S3 access key you create in Supabase for each bucket',
                ],
            },
            {
                title: 'What stays at Supabase',
                points: [
                    'Edge Functions and their secrets. They keep running at Supabase',
                    'Auth hooks, phone sign-in, SAML and CAPTCHA. Set them up on the Auth service',
                    'The publishable and secret keys (`sb_publishable_…`, `sb_secret_…`). Apps switch to the `anon` and `service_role` keys',
                    'Passwords of your own database roles. Set them again with `ALTER ROLE … PASSWORD`',
                    'Read replicas and branches',
                ],
            },
            {
                title: 'After the import',
                points: [
                    'Point `NEXT_PUBLIC_SUPABASE_URL` or `SUPABASE_URL` at the gateway’s launchroom address. An app deployed on launchroom gets it by connecting to the Supabase service',
                    'Add the gateway’s address followed by `/auth/v1/callback` as a redirect URL in each sign-in provider’s console',
                    'Paste the SMTP password and each provider’s client secret, which Supabase never hands out',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create an access token at Supabase',
                    body: 'Open Account → Access Tokens and generate a token. Give it Read only access to Organizations, Projects, API key secrets, Data API JWT secret, Auth config, Data API config, Storage, Edge Functions, Connection pooling and Network restrictions, and Read and write access to Database. In the dashboard, open New project and choose Another platform, then paste the token.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom deploys the Supabase template first, then copies the database through Supabase’s session pooler. Restore paused projects at Supabase before you start.',
                },
                {
                    title: 'Add the Storage keys',
                    body: 'For each bucket, create a key under Project Settings → Storage → S3 access keys in Supabase and paste it, or keep the files at Supabase. Delete the key when the import is done.',
                },
                {
                    title: 'Point your apps at the new address',
                    body: 'Change the Supabase URL in your apps to the gateway’s address, add the new callback URL at each sign-in provider, and run Copy latest data right before you switch.',
                },
            ],
        },
        faq: [
            {
                q: 'Why does the token need write access to Database?',
                a: 'launchroom opens a temporary read-only database login for the copy, the same one `supabase db dump` uses, and Supabase files that under write access. Nothing in your database changes, and the login expires on its own.',
            },
            {
                q: 'My project has network restrictions. What do I do?',
                a: 'Open Database Settings → Network Restrictions in Supabase, add the public IPv4 address of each launchroom server that may get the database, then choose Check again. Remove the addresses when the move is done.',
            },
            {
                q: 'My frontend runs on Vercel or Netlify. Does it switch over?',
                a: 'An app imported from Vercel or Netlify in another import keeps calling Supabase Cloud until you connect it to the imported Supabase. The review of that import says so.',
            },
            {
                q: 'Has the Supabase importer been tested against a live account?',
                a: 'It is tested against a replay of the documented Supabase API and a Postgres seeded with Supabase-like data, not a recorded live account. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#supabase', label: 'Supabase details' },
            { href: '/docs/projects/supabase', label: 'Supabase on launchroom' },
        ],
        related: ['vercel', 'netlify', 'railway', 'render', 'heroku', 'fly'],
    },
    {
        slug: 'caprover',
        metaTitle: 'Migrate from CapRover to launchroom',
        metaDescription:
            'Import CapRover projects, apps, one-click databases with their data, variables, volumes and domains into launchroom, on a new server or the same one.',
        label: 'From CapRover',
        title: 'Move your CapRover apps to launchroom.',
        lead: 'launchroom signs in to CapRover once and rebuilds your projects, apps, one-click databases with their data, variables, volumes and custom domains. Install it on a new server, or on the server CapRover runs on. CapRover keeps serving until you switch.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Your password isn’t stored',
                text: 'CapRover has no API keys. launchroom signs in with your dashboard password once and keeps only the session, which lasts 20 days.',
            },
            {
                title: 'One-click databases become managed',
                text: 'Apps that run a PostgreSQL, MySQL, MariaDB, MongoDB or Redis image become managed databases, and apps that reach them are connected.',
            },
            {
                title: 'Same server or a new one',
                text: 'Install launchroom beside CapRover and switch ports 80 and 443 over at the end, or use a new server and switch DNS per domain.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Projects and apps. Apps outside a project get a project of their own, joined with the databases they use',
                    'Image apps keep their image. Apps deployed from a repository keep their repository and branch, and launchroom reads their `captain-definition`',
                    'Variables, the instance count and the container HTTP port. Apps with Do not expose as web app become workers',
                    'Custom domains with their redirect. The `*.<root domain>` addresses are dropped',
                    'Volumes, created empty, and host paths, which become volumes',
                    'One-click databases with their data. Redis starts empty',
                ],
            },
            {
                title: 'How launchroom reaches CapRover',
                body: [
                    'launchroom connects to the address you open the CapRover dashboard at, with your dashboard password and a two-factor code when it is on.',
                    'A database with a port mapping under App Configs → Port Mapping is copied through that port. When CapRover runs on the same server as launchroom and you allow reading the server, databases are copied on the server itself.',
                ],
            },
            {
                title: 'What stays in CapRover',
                points: [
                    'HTTP basic auth, custom nginx configuration, pre-deploy scripts and service update overrides',
                    'Port mappings of apps',
                    'Swarm placement and volume contents',
                    'Images from a private registry, which the import treats as public',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom',
                    body: 'On a new server, run the install command. To use the server CapRover runs on, install with `--side-by-side` and a domain for the dashboard instead.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Connect CapRover',
                    body: 'In the dashboard, open New project and choose Another platform. Enter the CapRover address, the dashboard password and the current two-factor code if it is on.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a database without a port mapping. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Check each app on its launchroom address',
                    body: 'Every app first runs on a launchroom address while CapRover still serves your domains.',
                },
                {
                    title: 'Copy the latest data and switch',
                    body: 'Stop writes in CapRover and run Copy latest data. On a new server, point each domain at it. On the same server, scale CapRover’s proxy to zero and select Switch now.',
                    code: 'docker service scale captain-nginx=0',
                },
            ],
        },
        faq: [
            {
                q: 'Can launchroom run on the same server as CapRover?',
                a: 'Yes. Install with `--side-by-side`. CapRover keeps ports 80 and 443 until you scale its proxy to zero and select Switch now, which moves every domain on the server at once. Switch back is available for seven days.',
            },
            {
                q: 'How do I end launchroom’s session in CapRover?',
                a: 'The session ends on its own after 20 days. To end it now, change the dashboard password in CapRover.',
            },
            {
                q: 'What about cron jobs?',
                a: 'CapRover has no cron jobs to read. Add them as cron jobs in launchroom after the import.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#caprover', label: 'CapRover details' },
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
        ],
        related: ['dokploy', 'coolify', 'portainer', 'docker-host', 'same-server'],
    },
    {
        slug: 'portainer',
        metaTitle: 'Migrate from Portainer to launchroom',
        metaDescription:
            'Import Portainer stacks, standalone containers, databases with their data and domains from proxy labels into launchroom on your own server.',
        label: 'From Portainer',
        title: 'Move your Portainer stacks to launchroom.',
        lead: 'launchroom reads Portainer through its API with an administrator’s access token and turns your stacks and standalone containers into launchroom projects, with databases, variables and domains from your proxy labels.',
        visual: { kind: 'screenshot', id: 'canvas' },
        facts: [
            {
                title: 'Stacks become projects',
                text: 'Each stack comes across through the Compose import, with its environment variables. Databases in the stack become managed databases.',
            },
            {
                title: 'Domains from your proxy labels',
                text: 'launchroom reads Traefik `Host(...)` rules, caddy-docker-proxy’s `caddy` label and nginx-proxy’s `VIRTUAL_HOST`.',
            },
            {
                title: 'Read only',
                text: 'launchroom reads Docker state through Portainer’s Docker proxy. It lists and inspects containers and images and changes nothing.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Stacks, through the Compose import, with their environment variables',
                    'Standalone containers: the image, the variables you set, the command, volumes and host folders',
                    'Containers on a network you created become one project named after the network. The others become a project each, joined with the databases they use',
                    'Containers that run a PostgreSQL, MySQL, MariaDB, MongoDB or Redis image become managed databases',
                    'Domains from Traefik, caddy-docker-proxy and nginx-proxy labels',
                ],
            },
            {
                title: 'How launchroom reaches Portainer',
                body: [
                    'launchroom connects to the address you open Portainer at, such as `https://portainer.example.com:9443`. A standalone database container with a published port is copied through that port. For a database inside a stack, upload a dump or start it empty.',
                    'For containers on a server you add to launchroom, the Docker host import reads them through launchroom’s own program on that server instead.',
                ],
            },
            {
                title: 'What stays in Portainer',
                points: [
                    'Portainer itself, and proxies and updaters such as Traefik, nginx-proxy and Watchtower, which launchroom replaces',
                    'Host networking, privileged mode, devices, proxy middlewares and password protection',
                    'Kubernetes and Edge environments',
                    'Volume contents. Upload the files after the import',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker works, for example a VPS with 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Create an access token in Portainer',
                    body: 'Sign in as an administrator, open My account → Access tokens and add a token. In the dashboard, open New project and choose Another platform, then paste the token and the Portainer address.',
                },
                {
                    title: 'Review the plan and start the import',
                    body: 'launchroom shows each project, the server it lands on and any question it needs you to answer, such as a database without a published port. Then it creates the projects, copies the data and deploys.',
                },
                {
                    title: 'Upload dumps for databases in stacks',
                    body: 'Make a dump on the host and upload it on the run page, or start the database empty.',
                    code: 'docker exec <container> pg_dump -Fc -U <user> <database> > db.dump',
                },
                {
                    title: 'Check each app and switch DNS',
                    body: 'Every app first runs on a launchroom address while your current setup still serves your domains. Point each domain at your server when it works there.',
                },
            ],
        },
        faq: [
            {
                q: 'Why does the token need an administrator?',
                a: 'A standard user’s token only sees what is shared with that user, so launchroom refuses it.',
            },
            {
                q: 'Does the import change anything in Portainer?',
                a: 'No. launchroom only reads. Delete the access token under My account → Access tokens when the move is done.',
            },
            {
                q: 'Can I run the import from the command line?',
                a: 'Yes. With the CLI signed in, run `launchroom import --source portainer --url https://portainer.example.com:9443 --token-stdin --everything --yes < token.txt`.',
            },
        ],
        docs: [
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
            { href: '/docs/migrate/from-another-platform#portainer', label: 'Portainer details' },
            { href: '/docs/migrate/from-another-platform#docker_host', label: 'Import from a Docker host' },
        ],
        related: ['docker-host', 'dokploy', 'coolify', 'caprover', 'same-server'],
    },
    {
        slug: 'docker-host',
        metaTitle: 'Migrate Docker Compose apps to launchroom',
        metaDescription:
            'Import apps you run with docker compose or docker run into launchroom. Databases are copied on the server itself, and nothing changes on the host.',
        label: 'From a Docker host',
        title: 'Move your Docker Compose apps to launchroom.',
        lead: 'For apps you run with `docker compose up -d` or `docker run` on a server, with no platform around them. launchroom reads the containers through its own program on that server and turns them into projects, with databases copied on the server itself.',
        visual: { kind: 'servers' },
        facts: [
            {
                title: 'No token',
                text: 'Add the server to launchroom, or install launchroom on it, and choose Docker host as the source.',
            },
            {
                title: 'Data stays on the server',
                text: 'Databases are copied on the server itself, without opening a port or sending the data anywhere else.',
            },
            {
                title: 'Permission for a limited time',
                text: 'Reading the server needs your permission on the server, for 7 days by default, and then turns itself off.',
            },
        ],
        sections: [
            {
                title: 'What comes across',
                points: [
                    'Each Compose project or swarm stack becomes a launchroom project',
                    'Containers on a network you created become one project named after the network. The rest become a project each, joined with the databases they use',
                    'Containers: the image, the variables you set, the command, volumes with their sizes, host folders and published ports',
                    'Containers that run a PostgreSQL, MySQL, MariaDB, MongoDB or Redis image become managed databases with their data',
                    'Domains from Traefik, caddy-docker-proxy and nginx-proxy labels',
                    'Volumes, copied on the server once you stop the containers that use them',
                ],
            },
            {
                title: 'How launchroom reads the server',
                body: [
                    'launchroom’s own program on the server reads the containers and changes nothing. Its own containers are never read. The project goes to that server when it has room; on another server, you upload a dump instead.',
                    'Volumes are copied through a helper that mounts them read-only and never starts. Folders of the server mounted into a container aren’t read: archive the folder and upload it on the service’s Data tab.',
                ],
            },
            {
                title: 'What is left out',
                points: [
                    'Containers started with `docker compose run`, and containers that stopped more than 30 days ago',
                    'The panels of other platforms, such as Portainer, Dokploy, Coolify and CapRover',
                    'Traefik, nginx-proxy and Watchtower, which launchroom replaces',
                    'Host networking, privileged mode, devices and the Docker socket',
                    'Swarm secrets and host crontabs. launchroom asks for secret values',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install launchroom or add the server',
                    body: 'Install launchroom on the server that runs your containers, or add that server to an existing launchroom.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Allow reading the server',
                    body: 'On the server where the dashboard runs, run this in the launchroom folder. Add `--volumes` to copy volumes. On other servers, run the install command again with `LR_HOST_INSPECTION=on`; the dashboard shows the exact command.',
                    code: 'sudo ./launchroom host-inspection on --volumes',
                },
                {
                    title: 'Choose Docker host and review the plan',
                    body: 'In the dashboard, open New project, choose Another platform, then Docker host and the server. launchroom shows each project and any question it needs you to answer, such as the repository of an image built on the server.',
                },
                {
                    title: 'Copy the volumes',
                    body: 'Stop the containers that use a volume, for example with `docker compose stop`, type the volume’s name and choose Copy from the server.',
                },
                {
                    title: 'Check each app and switch',
                    body: 'Every app first runs on a launchroom address. Point each domain at your server when it works there. On a server where another proxy holds ports 80 and 443, install side by side and switch the whole server at once.',
                },
            ],
        },
        faq: [
            {
                q: 'Does the import change anything on the server?',
                a: 'No. launchroom reads the containers and copies data into new databases and volumes. Reading turns itself off after the days you allowed, or earlier with `sudo ./launchroom host-inspection off`.',
            },
            {
                q: 'How long does reading stay allowed?',
                a: 'Seven days by default. Choose between 1 and 30 days with `--days` on the helper, or `LR_HOST_INSPECTION_DAYS` on the installer.',
            },
            {
                q: 'What about files in bind mounts?',
                a: 'They aren’t read. Archive the folder, for example with `sudo tar -C /srv/shop/uploads -czf uploads.tar.gz .`, and upload it on the service’s Data tab.',
            },
            {
                q: 'Has the Docker host import been tested on real servers?',
                a: 'It is built and checked in launchroom’s development setup, not against a recorded production server. If something doesn’t come across as expected, open an issue on GitHub with what you saw.',
            },
        ],
        docs: [
            { href: '/docs/migrate/from-another-platform#docker_host', label: 'Docker host details' },
            { href: '/docs/migrate/from-another-platform#docker-host-volumes', label: 'Copy volumes' },
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
        ],
        related: ['same-server', 'portainer', 'dokploy', 'coolify', 'caprover'],
    },
    {
        slug: 'same-server',
        metaTitle: 'Migrate to launchroom on the server you already have',
        metaDescription:
            'Install launchroom beside Dokploy, Coolify, CapRover or Easypanel on one server, move your apps, then switch ports 80 and 443 over in one step.',
        label: 'On the same server',
        title: 'Move to launchroom without a second server.',
        lead: 'If your apps run on Dokploy, Coolify, CapRover or Easypanel on one server, install launchroom on that same server. The old platform keeps serving your apps until you switch. The switch moves every domain on the server to launchroom at once, and Switch back undoes it.',
        visual: { kind: 'servers' },
        facts: [
            {
                title: 'No DNS changes',
                text: 'Your domains already point at the server. launchroom takes over ports 80 and 443 when you switch.',
            },
            {
                title: 'Data copied on the server',
                text: 'Databases and volumes are copied on the same server, without opening anything to the internet.',
            },
            {
                title: 'Switch back for seven days',
                text: 'launchroom never stops or changes the old platform, so you can return to it after the switch.',
            },
        ],
        sections: [
            {
                title: 'How it works',
                body: [
                    'Only one program can serve ports 80 and 443. Until you switch, the old platform’s proxy keeps them and launchroom’s web server waits on ports only the server itself can reach. You open the dashboard through an SSH tunnel in the meantime.',
                    'launchroom gets certificates through your DNS provider while the other proxy holds the ports, so the dashboard and your apps have certificates before the switch.',
                ],
            },
            {
                title: 'Stop the old proxy',
                points: [
                    'Dokploy: `docker update --restart=no dokploy-traefik && docker stop dokploy-traefik`. The Dokploy panel keeps working on port 3000',
                    'Coolify: Servers → your server → Proxy → Stop. The Coolify panel keeps working on port 8000',
                    'CapRover: `docker service scale captain-nginx=0`',
                    'Easypanel: find its proxy with `docker service ls`, then scale it to 0. This wasn’t tested yet',
                ],
            },
            {
                title: 'What to know before you switch',
                points: [
                    'Your old apps are offline between stopping the old proxy and Switch now, so do both right after each other',
                    'Passkeys can’t be added through the tunnel. Add one after the switch, at the dashboard’s own address',
                    'On a Docker swarm server, launchroom runs beside the swarm and never joins or leaves it',
                    'Let’s Encrypt issues at most 50 new certificates per registered domain per week. With more than 40 names under one domain, add the DNS provider and let the certificates be issued before you switch',
                ],
            },
        ],
        steps: {
            title: 'How the move works',
            items: [
                {
                    title: 'Install with --side-by-side',
                    body: 'You need a domain you manage for the dashboard, with an A record pointing at the server. When the installer finds a known platform’s proxy on ports 80 and 443, it asks to install beside it.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh -s -- --side-by-side --domain launchroom.example.com',
                },
                {
                    title: 'Open the dashboard through an SSH tunnel',
                    body: 'Keep the tunnel open, then create your account with the setup link the installer prints. The link works once, for 60 minutes.',
                    code: 'ssh -L 8000:127.0.0.1:8000 <user>@<server>',
                },
                {
                    title: 'Add your DNS provider',
                    body: 'Get started asks for it first. launchroom creates a TXT record there for each certificate.',
                },
                {
                    title: 'Allow reading the server and import your apps',
                    body: 'Import your projects from the old platform, or deploy them from their repositories. Each app runs in launchroom while the old platform still serves its domains. Copy the latest data right before you switch.',
                    code: 'sudo ./launchroom host-inspection on --volumes',
                },
                {
                    title: 'Stop the old proxy and select Switch now',
                    body: 'The server page shows a Switch this server card with the steps for your platform. When it shows both ports free, select Switch now. launchroom then checks from outside that it answers on both ports.',
                },
            ],
        },
        faq: [
            {
                q: 'How do I switch back?',
                a: 'For seven days after the switch, the card offers Switch back. Select it first, then start the old proxy again. The old platform was never changed, so it serves your apps as before.',
            },
            {
                q: 'Can I import apps I run with plain docker compose on this server?',
                a: 'Yes. Import them as a Docker host. Their databases and volumes are copied on the same server.',
            },
            {
                q: 'When do I remove the old platform?',
                a: 'When everything runs in launchroom, uninstall it with its own instructions. If it made the server part of a Docker swarm, `docker swarm leave --force` removes the swarm and its services. launchroom doesn’t use the swarm and keeps running.',
            },
            {
                q: 'Has the switch been tested with every platform?',
                a: 'The steps for Dokploy, Coolify and CapRover are documented per platform. Easypanel wasn’t tested yet: check its proxy’s service name with `docker service ls` before you scale it.',
            },
        ],
        docs: [
            { href: '/docs/migrate/same-server', label: 'Install beside your current platform' },
            { href: '/docs/migrate/from-another-platform#docker-host-database-data', label: 'Copy data on the server' },
            { href: '/docs/migrate/import-projects', label: 'Import from another platform' },
        ],
        related: ['dokploy', 'coolify', 'caprover', 'docker-host', 'portainer'],
    },
];
