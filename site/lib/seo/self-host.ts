import type { SeoLink, SeoPage } from './types';

/**
 * "Self-host <app>" pages (docs/21 §8), one per template in
 * dashboard/resources/templates. Versions, services and memory notes come
 * from the template files; keep them in step when a template changes.
 * The stacks (Next.js, Laravel, Django, Rails) build your own repository and
 * have no page here.
 */

const INSTALL = 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh';

const templatesDoc: SeoLink = { href: '/docs/projects/templates-and-compose', label: 'Templates' };
const updatesDoc: SeoLink = { href: '/docs/projects/keep-apps-up-to-date', label: 'Keep apps up to date' };
const backupsDoc: SeoLink = { href: '/docs/databases/backups', label: 'Backups' };

/** The three steps every template page ends with. */
function templateSteps(name: string, server: string, deploy: string): NonNullable<SeoPage['steps']> {
    return {
        title: `Start ${name}`,
        items: [
            { title: 'Install launchroom on a server', body: server, code: INSTALL },
            {
                title: 'Open the template',
                body: `In the dashboard, open New project, choose All templates and pick ${name}.`,
            },
            { title: 'Enter a domain and deploy', body: deploy },
        ],
    };
}

/** FAQ entry for adding the template to a project that already exists. */
function existingProjectFaq(name: string): { q: string; a: string } {
    return {
        q: `Can I add ${name} to an existing project?`,
        a: `Yes. On the project’s canvas, choose Add, then From the catalog, and pick ${name}. The services are staged and go live when you deploy.`,
    };
}

export const selfHostPages: SeoPage[] = [
    {
        slug: 'supabase',
        metaTitle: 'Self-host Supabase with HTTPS and daily backups',
        metaDescription:
            'Run Supabase on your own server from a launchroom template: Postgres, auth, REST API, realtime, storage and Studio behind one HTTPS gateway.',
        label: 'Supabase',
        title: 'Self-host Supabase on your own server.',
        lead: 'Start Supabase from a template: launchroom runs Supabase’s self-hosted stack behind one gateway on your domain, generates its JWT secret and API keys, and backs up the database and files every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'supabase', subtitle: 'Kong 3.9 gateway', kind: 'image', note: 'Public at your domain' },
                { name: 'studio', subtitle: 'supabase/studio', kind: 'image', note: 'Behind the gateway sign-in' },
                { name: 'auth', subtitle: 'supabase/gotrue 2.197', kind: 'image' },
                { name: 'rest', subtitle: 'PostgREST 14.18', kind: 'image' },
                { name: 'realtime', subtitle: 'supabase/realtime 2.143', kind: 'image' },
                { name: 'storage', subtitle: 'supabase/storage-api 1.81', kind: 'image', note: 'Files on a volume' },
                { name: 'meta', subtitle: 'supabase/postgres-meta 0.100', kind: 'image' },
                { name: 'db', subtitle: 'supabase/postgres 17.6', kind: 'image', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'One public address',
                text: 'Only the gateway is public. Studio, auth, the REST API and the database stay on the environment’s private network.',
            },
            {
                title: 'Keys reach your app',
                text: 'Connect an app to Supabase on the canvas and it gets `NEXT_PUBLIC_SUPABASE_URL`, `NEXT_PUBLIC_SUPABASE_ANON_KEY` and `SUPABASE_SERVICE_ROLE_KEY`.',
            },
            {
                title: 'Secrets per environment',
                text: '`JWT_SECRET`, the anon and service role keys and the Studio password are generated for each environment and preview.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'The Kong gateway as the only public service, with Studio behind its sign-in',
                    'Auth (GoTrue), PostgREST, Realtime, the Storage API and Postgres Meta on the private network',
                    'Supabase’s own Postgres 17 image with its roles and extensions, and volumes for its data and configuration',
                    'Volumes for stored files and Studio’s saved snippets',
                    'Images for amd64 and arm64 servers, each pinned by digest',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Supabase needs its own Postgres image, so the database runs as an image service and is backed up as a volume. The database pauses while its volume is read. Point-in-time recovery isn’t available for it.',
                    'Once backup storage is connected, the database, the stored files and Studio’s snippets are backed up every day to your own S3 bucket. launchroom checks the images for newer releases and updates with a backup first.',
                ],
            },
            {
                title: 'Not included',
                points: [
                    'Logs and analytics in Studio',
                    'Edge Functions',
                    'Image transformations',
                    'The connection pooler',
                ],
            },
        ],
        steps: templateSteps(
            'Supabase',
            'Any Linux server with Docker and at least 8 GB of memory, so Supabase has room next to launchroom.',
            'The domain serves the API and Studio and is optional. Press Deploy. The first deploy downloads about 1.5 GB of images and sets up the database, which takes a few minutes.',
        ),
        faq: [
            {
                q: 'How much memory does Supabase need?',
                a: 'Plan for 3 to 4 GB for the whole stack. The database gets 1 GB, and the other services between 128 and 512 MB each.',
            },
            {
                q: 'How do I sign in to Studio?',
                a: 'Open the gateway’s address. The user is `supabase` and the password is `DASHBOARD_PASSWORD` in the Supabase service’s variables. Revealing it needs the permission to reveal secrets.',
            },
            {
                q: 'Can I move a project from Supabase Cloud?',
                a: 'Yes. Import reads a Supabase Cloud project and creates this template with its database, users and keys. The Supabase guide covers the steps.',
            },
        ],
        docs: [{ href: '/docs/projects/supabase', label: 'Supabase' }, templatesDoc, backupsDoc],
    },
    {
        slug: 'n8n',
        metaTitle: 'Self-host n8n with Postgres, HTTPS and backups',
        metaDescription:
            'Run n8n on your own server from a launchroom template: n8n with PostgreSQL, HTTPS on your domain, daily backups and update checks.',
        label: 'n8n',
        title: 'Self-host n8n on your own server.',
        lead: 'Start n8n from a template: launchroom creates n8n with a PostgreSQL database, gives it HTTPS on your domain, generates its encryption key and backs up its data every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'n8n', subtitle: 'n8nio/n8n 2.44', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 17', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Webhooks work on your domain',
                text: 'The webhook and editor URLs follow the app’s public address, so workflows that receive webhooks work from the first start.',
            },
            {
                title: 'Credentials stay readable after a restore',
                text: '`N8N_ENCRYPTION_KEY` is generated once per environment and stored as a secret with the rest of the project.',
            },
            {
                title: 'Updates with a backup first',
                text: 'launchroom checks for new n8n releases and offers the update with a backup and an automatic rollback.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'n8n from the official `n8nio/n8n` image, pinned to a tested version, with 1 GB of memory',
                    'A managed PostgreSQL 17 database for workflows, executions and credentials',
                    'A volume for `/home/node/.n8n`',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and the volume are backed up every day to your own S3 bucket. Turn on point-in-time recovery to restore PostgreSQL to any second of the retention window.',
                    'launchroom checks the n8n image for newer releases twice a day. An update backs up the data, deploys the new version and rolls back on its own if n8n doesn’t come up.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'n8n is published under the Sustainable Use License, which allows self-hosting for your own use. Read its terms before you offer n8n to others.',
                    'Keep the project’s backups or a copy of the encryption key. Without the key, restored credentials can’t be decrypted.',
                ],
            },
        ],
        steps: {
            title: 'Start n8n',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
                    code: 'curl -fsSL https://launchroom.vantezzen.io/install | sudo sh',
                },
                {
                    title: 'Open the template',
                    body: 'In the dashboard, open New project, choose All templates and pick n8n.',
                },
                {
                    title: 'Enter a domain and deploy',
                    body: 'The domain is optional. Press Deploy, and launchroom creates the database, starts n8n and gets the certificate.',
                },
            ],
        },
        faq: [
            {
                q: 'How much memory does n8n need?',
                a: 'The template gives n8n 1 GB and the database 512 MB. A server with 4 GB runs n8n, launchroom and a few other apps.',
            },
            {
                q: 'Can I add n8n to an existing project?',
                a: 'Yes. On the project’s canvas, choose Add, then From the catalog, and pick n8n. The services are staged and go live when you deploy.',
            },
            {
                q: 'Can I move my n8n to another server later?',
                a: 'Yes. Move to another server moves everything on a server to a new one. The database and the volume are copied live, and n8n stops only while its data is copied.',
            },
        ],
        docs: [
            { href: '/docs/projects/templates-and-compose', label: 'Templates' },
            { href: '/docs/projects/keep-apps-up-to-date', label: 'Keep apps up to date' },
            { href: '/docs/databases/backups', label: 'Backups' },
        ],
    },
    {
        slug: 'nextcloud',
        metaTitle: 'Self-host Nextcloud with Postgres, HTTPS and backups',
        metaDescription:
            'Run Nextcloud on your own server from a launchroom template: Nextcloud with PostgreSQL and Valkey, HTTPS on your domain and daily backups of your files.',
        label: 'Nextcloud',
        title: 'Self-host Nextcloud on your own server.',
        lead: 'Start Nextcloud from a template: launchroom creates Nextcloud with a PostgreSQL database and Valkey, installs it on the first start, gives it HTTPS on your domain and backs up your files every day.',
        visual: {
            kind: 'stack',
            services: [
                {
                    name: 'nextcloud',
                    subtitle: 'nextcloud 35.0 (Apache)',
                    kind: 'image',
                    note: 'Public at your domain',
                },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
                { name: 'cache', subtitle: 'Valkey 8', kind: 'database', note: 'Locking and caching' },
            ],
        },
        facts: [
            {
                title: 'Sync apps get through the firewall',
                text: 'The template adds exceptions for the two firewall rules WebDAV trips, only under `/remote.php/`.',
            },
            {
                title: 'Large uploads',
                text: 'PHP accepts uploads up to 16 GB. Your files live on the service’s volume at `/var/www/html`.',
            },
            {
                title: 'Background jobs included',
                text: 'Nextcloud’s background jobs run every 5 minutes inside the container. You don’t add a cron job.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Nextcloud from the official Apache image, with 1 GB of memory',
                    'A managed PostgreSQL 18 database and Valkey 8 for file locking and caching',
                    'A volume for `/var/www/html` with your files, the configuration and installed apps',
                    'An `admin` account with a generated `NEXTCLOUD_ADMIN_PASSWORD`',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, PostgreSQL, Valkey and the files volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the Nextcloud image for newer releases twice a day. An update backs up the data first and rolls back if Nextcloud doesn’t come up.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'The first start installs Nextcloud and takes a few minutes before the address answers.',
                    'Images, PDFs, archives and other binary files upload in Block mode. A text file that looks like code, or a Markdown or CSV file uploaded in the browser, can still be blocked. Add an exception from the blocked request on the Security page.',
                    'A domain you add later also goes into Nextcloud’s trusted domains, in Administration settings or `config.php`.',
                ],
            },
        ],
        steps: templateSteps(
            'Nextcloud',
            'Any Linux server with Docker and the disk space your files need, for example a VPS with 4 GB of memory.',
            'The domain is optional. Press Deploy, and launchroom creates the databases, installs Nextcloud and gets the certificate.',
        ),
        faq: [
            {
                q: 'How much memory does Nextcloud need?',
                a: 'Plan for 1 GB for Nextcloud and 512 MB for the database, plus the disk your files need.',
            },
            {
                q: 'How do I sign in?',
                a: 'Sign in as `admin` with `NEXTCLOUD_ADMIN_PASSWORD` from the Nextcloud service’s variables.',
            },
            {
                q: 'Do the desktop and mobile apps work?',
                a: 'Yes. They sync over WebDAV under `/remote.php/`, and the template’s firewall exceptions cover it. The sheet shows the exceptions before you create the project.',
            },
        ],
        docs: [templatesDoc, { href: '/docs/security/firewall-exceptions', label: 'Firewall exceptions' }, backupsDoc],
    },
    {
        slug: 'umami',
        metaTitle: 'Self-host Umami analytics with Postgres and backups',
        metaDescription:
            'Run Umami on your own server from a launchroom template: cookie-free analytics with PostgreSQL, HTTPS on your domain, daily backups and update checks.',
        label: 'Umami',
        title: 'Self-host Umami on your own server.',
        lead: 'Start Umami from a template: launchroom creates Umami with a PostgreSQL database, gives it HTTPS on your domain, generates its app secret and backs up the database every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'umami', subtitle: 'umami 3.4', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 17', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Analytics without cookies',
                text: 'Umami counts visitors, pages and referrers without cookies or tracking banners.',
            },
            {
                title: 'All data in Postgres',
                text: 'Umami keeps everything in its database. There are no volumes to back up.',
            },
            {
                title: 'Found from the repository',
                text: 'Paste `github.com/umami-software/umami` on New project and launchroom recommends this template.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Umami from the official `ghcr.io/umami-software/umami` image, pinned to a tested version',
                    'A managed PostgreSQL 17 database',
                    'A generated `APP_SECRET`',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database is backed up every day to your own S3 bucket. Turn on point-in-time recovery to restore it to any second of the retention window.',
                    'launchroom checks the Umami image for newer releases twice a day and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'Umami',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional. Press Deploy, then add Umami’s tracking script to your sites.',
        ),
        faq: [
            {
                q: 'What is the first login?',
                a: 'Umami starts with its published default, `admin` with the password `umami`. Change the password right after you first sign in.',
            },
            {
                q: 'How much memory does Umami need?',
                a: 'Umami is light. The database gets 512 MB, and a server with 4 GB runs Umami, launchroom and other apps.',
            },
            existingProjectFaq('Umami'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'plausible',
        metaTitle: 'Self-host Plausible Analytics with ClickHouse and backups',
        metaDescription:
            'Run Plausible Community Edition on your own server from a launchroom template: ClickHouse and PostgreSQL, HTTPS on your domain and daily backups.',
        label: 'Plausible',
        title: 'Self-host Plausible on your own server.',
        lead: 'Start Plausible Community Edition from a template: launchroom creates Plausible with a managed ClickHouse for events and PostgreSQL for accounts, gives it HTTPS on your domain and backs up both every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'plausible', subtitle: 'community-edition 3.2', kind: 'image', note: 'Public at your domain' },
                { name: 'events', subtitle: 'ClickHouse 26.8', kind: 'database', note: 'Backed up daily' },
                { name: 'db', subtitle: 'PostgreSQL 17', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'ClickHouse sized for merges',
                text: 'The events database gets 1 GB of memory, because ClickHouse runs out of memory on merges at the 512 MB default.',
            },
            {
                title: 'Sign-up closes itself',
                text: 'Registration is open for the first account. After that, new accounts need an invitation.',
            },
            {
                title: 'Secrets generated',
                text: '`SECRET_KEY_BASE` and `TOTP_VAULT_KEY` are generated for each environment and stored as secrets.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Plausible Community Edition, which creates its databases and runs migrations on start',
                    'A managed ClickHouse 26.8 for events and a managed PostgreSQL 17 for accounts',
                    'A volume for `/var/lib/plausible`',
                    'An HTTPS address your sites send events to, or your own domain',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, ClickHouse, PostgreSQL and the volume are backed up every day to your own S3 bucket. ClickHouse uses its own `BACKUP` command, and every week launchroom restores each backup to check it.',
                    'launchroom checks the Plausible image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: ['Plausible Community Edition is published under the AGPL-3.0.'],
            },
        ],
        steps: templateSteps(
            'Plausible',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'Enter the domain your sites should send events to, or leave it empty for a generated one. Press Deploy and create your account.',
        ),
        faq: [
            {
                q: 'How much memory does Plausible need?',
                a: 'ClickHouse gets 1 GB and PostgreSQL 512 MB, plus Plausible itself. A server with 4 GB runs it next to launchroom.',
            },
            {
                q: 'Can I change the domain later?',
                a: 'Yes. Your sites send events to that address, so update the tracking script on your sites when you change it.',
            },
            existingProjectFaq('Plausible'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'uptime-kuma',
        metaTitle: 'Self-host Uptime Kuma with HTTPS and daily backups',
        metaDescription:
            'Run Uptime Kuma on your own server from a launchroom template: status pages and alerts with HTTPS on your domain, daily backups and update checks.',
        label: 'Uptime Kuma',
        title: 'Self-host Uptime Kuma on your own server.',
        lead: 'Start Uptime Kuma from a template: launchroom runs Uptime Kuma 2, gives it HTTPS on your domain and backs up its data every day.',
        visual: {
            kind: 'stack',
            services: [
                {
                    name: 'uptime-kuma',
                    subtitle: 'uptime-kuma 2.5 (rootless)',
                    kind: 'image',
                    note: 'Public at your domain',
                },
            ],
        },
        facts: [
            {
                title: 'Rootless image',
                text: 'The template runs the rootless Uptime Kuma 2 image, pinned to a tested version.',
            },
            {
                title: 'One volume',
                text: 'Monitors, history and settings live in SQLite on the `/app/data` volume.',
            },
            {
                title: 'Your account on first visit',
                text: 'Open the address after the deploy and create the admin account.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Uptime Kuma from `louislam/uptime-kuma` with SQLite',
                    'A volume for `/app/data`',
                    'An HTTPS address for the dashboard and status pages, or your own domain',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket. SQLite writes its files in place, so set the volume to Pauses while reading in the service’s Settings → Backups.',
                    'launchroom checks the image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'A monitor on the same server as your apps can’t tell you when that server goes down. If you have a second server, run Uptime Kuma there.',
                ],
            },
        ],
        steps: templateSteps(
            'Uptime Kuma',
            'Any Linux server with Docker. A small VPS is enough.',
            'The domain is optional. Press Deploy, open the address and create the admin account.',
        ),
        faq: [
            {
                q: 'Does Uptime Kuma need a database?',
                a: 'No. It uses SQLite on its volume, which is backed up with the volume.',
            },
            existingProjectFaq('Uptime Kuma'),
            {
                q: 'How do updates work?',
                a: 'launchroom tells you when a new Uptime Kuma release is out. An update backs up the volume, deploys the new version and rolls back if it doesn’t come up.',
            },
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'ghost',
        metaTitle: 'Self-host Ghost with MySQL, HTTPS and backups',
        metaDescription:
            'Run Ghost on your own server from a launchroom template: Ghost with MySQL 8.4, HTTPS on your domain, daily backups and update checks.',
        label: 'Ghost',
        title: 'Self-host Ghost on your own server.',
        lead: 'Start Ghost from a template: launchroom creates Ghost with a MySQL database, gives it HTTPS on your domain and backs up the database and your content every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'ghost', subtitle: 'ghost 6.71 (alpine)', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'MySQL 8.4', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Links follow your domain',
                text: 'Ghost links every page to the domain you enter, so enter the one your readers will use.',
            },
            {
                title: 'Content on a volume',
                text: 'Images and themes live on the `/var/lib/ghost/content` volume and are backed up with it.',
            },
            {
                title: 'No passwords in the template',
                text: 'Database credentials come from the managed MySQL and reach Ghost through a connection.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Ghost from the official alpine image, pinned to a tested version',
                    'A managed MySQL 8.4 database',
                    'A volume for `/var/lib/ghost/content`',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and the content volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the Ghost image for newer releases twice a day. An update backs up the data first and rolls back if Ghost doesn’t come up.',
                ],
            },
        ],
        steps: templateSteps(
            'Ghost',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'Enter your blog’s domain. Press Deploy, then open `/ghost` on the address to create the owner account.',
        ),
        faq: [
            {
                q: 'How do I create the owner account?',
                a: 'Open `/ghost` on your address after the deploy. The first account you create there is the owner.',
            },
            {
                q: 'Can I add the domain later?',
                a: 'Yes, but Ghost writes links with its domain. Enter the final domain before you publish, so links don’t point at the generated address.',
            },
            existingProjectFaq('Ghost'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'appwrite',
        metaTitle: 'Self-host Appwrite with Postgres, Redis and backups',
        metaDescription:
            'Run Appwrite on your own server from a launchroom template: auth, databases, storage and realtime behind one HTTPS address, with daily backups.',
        label: 'Appwrite',
        title: 'Self-host Appwrite on your own server.',
        lead: 'Start Appwrite from a template: launchroom creates the API, console, realtime and workers with a managed PostgreSQL and Redis, puts them behind one address on your domain and backs up the data every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'appwrite', subtitle: 'nginx router', kind: 'image', note: 'Public at your domain' },
                { name: 'api', subtitle: 'appwrite 2.7', kind: 'image' },
                { name: 'console', subtitle: 'Appwrite console', kind: 'image' },
                { name: 'realtime', subtitle: 'appwrite 2.7', kind: 'image' },
                { name: 'worker', subtitle: 'All queues', kind: 'worker' },
                { name: 'scheduler', subtitle: 'appwrite 2.7', kind: 'worker' },
                { name: 'maintenance', subtitle: 'appwrite 2.7', kind: 'worker' },
                { name: 'interval', subtitle: 'appwrite 2.7', kind: 'worker' },
                { name: 'storage', subtitle: 'versitygw 1.11', kind: 'image', note: 'Files on a volume' },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
                { name: 'cache', subtitle: 'Redis 7', kind: 'database' },
            ],
        },
        facts: [
            {
                title: 'One public address',
                text: 'A router serves the API, realtime and the console on one address. Every other service stays private.',
            },
            {
                title: 'Files in S3-compatible storage',
                text: 'Uploads go to a private versitygw gateway that keeps them on a volume.',
            },
            {
                title: 'Keys generated once',
                text: '`_APP_OPENSSL_KEY_V1` encrypts Appwrite’s stored secrets. It is generated per environment. Never change it after the first start.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'The Appwrite API, console and realtime services, and the worker, scheduler, maintenance and interval processes',
                    'A managed PostgreSQL 18 with pgvector and a managed Redis 7',
                    'A private S3-compatible storage service with a volume for uploaded files',
                    'An nginx router as the only public service',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, PostgreSQL, Redis and the storage volume are backed up every day to your own S3 bucket.',
                    'launchroom checks every image for newer releases twice a day and updates with a backup first.',
                ],
            },
            {
                title: 'Not included',
                points: [
                    'Functions and Sites. Appwrite runs them through the server’s Docker socket, which launchroom never hands to a service. Turn them off per project in the console’s settings.',
                    'Usage statistics, which need ClickHouse.',
                ],
            },
        ],
        steps: templateSteps(
            'Appwrite',
            'Any Linux server with Docker and at least 8 GB of memory, so Appwrite has room next to launchroom.',
            'The domain is optional. Press Deploy. The first start sets up the database and takes a few minutes.',
        ),
        faq: [
            {
                q: 'How much memory does Appwrite need?',
                a: 'Plan for 4 GB for the whole stack. The API gets 1 GB, the other services between 128 and 512 MB each.',
            },
            {
                q: 'How do I create the first account?',
                a: 'Open the address after the deploy to create the first console account. New console accounts after that need an invitation.',
            },
            {
                q: 'How does Appwrite send email?',
                a: 'Add the `_APP_SMTP_*` settings to the API and Worker services. Appwrite then sends sign-in and invitation emails.',
            },
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'wordpress',
        metaTitle: 'Self-host WordPress with MariaDB, HTTPS and backups',
        metaDescription:
            'Run WordPress on your own server from a launchroom template: WordPress with MariaDB, HTTPS on your domain, daily backups and update checks.',
        label: 'WordPress',
        title: 'Self-host WordPress on your own server.',
        lead: 'Start WordPress from a template: launchroom creates WordPress with a MariaDB database, gives it HTTPS on your domain and backs up the database and your files every day.',
        visual: {
            kind: 'stack',
            services: [
                {
                    name: 'wordpress',
                    subtitle: 'wordpress 6.9 (PHP 8.4)',
                    kind: 'image',
                    note: 'Public at your domain',
                },
                { name: 'db', subtitle: 'MariaDB 12.3', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Themes and uploads on a volume',
                text: 'WordPress core, themes, plugins and uploads live on the `/var/www/html` volume.',
            },
            {
                title: 'Managed MariaDB',
                text: 'The database is a managed MariaDB 12.3, backed up with its own dump tool.',
            },
            {
                title: 'No passwords in the template',
                text: 'Database credentials come from the managed database and reach WordPress through a connection.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'WordPress from the official Apache image with PHP 8.4',
                    'A managed MariaDB 12.3 database',
                    'A volume for `/var/www/html`',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and the volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the WordPress image for newer releases twice a day. An update brings new PHP and Apache versions, with a backup first.',
                    'WordPress itself lives on the volume and updates in its own admin area under Dashboard → Updates, like plugins and themes. Make a backup in launchroom before a major version.',
                ],
            },
            {
                title: 'Good to know',
                points: ['WordPress is published under the GPL-2.0 or later.'],
            },
        ],
        steps: templateSteps(
            'WordPress',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'Enter your site’s domain, since WordPress links pages to it. Press Deploy, open the address, pick a language and create the admin account.',
        ),
        faq: [
            {
                q: 'How do I create the admin account?',
                a: 'Open the address after the deploy. WordPress asks for a language and then for the admin account.',
            },
            {
                q: 'Is the database MySQL?',
                a: 'It is MariaDB, which WordPress supports. It runs as a managed database with daily backups.',
            },
            existingProjectFaq('WordPress'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'grafana',
        metaTitle: 'Self-host Grafana with Postgres, HTTPS and backups',
        metaDescription:
            'Run Grafana on your own server from a launchroom template: Grafana OSS with PostgreSQL, HTTPS on your domain, closed sign-up and daily backups.',
        label: 'Grafana',
        title: 'Self-host Grafana on your own server.',
        lead: 'Start Grafana from a template: launchroom creates Grafana OSS with a PostgreSQL database for users, dashboards and alert rules, gives it HTTPS on your domain and backs it up every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'grafana', subtitle: 'grafana 13.3', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Sign-up closed',
                text: 'Nobody can register on their own. You sign in as admin and invite your team.',
            },
            {
                title: 'Dashboards in Postgres',
                text: 'Users, dashboards and alert rules live in a managed PostgreSQL 18 with daily backups.',
            },
            {
                title: 'Prometheus next door',
                text: 'A Prometheus from the catalog in the same project is at `http://prometheus:9090`.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Grafana OSS with 512 MB of memory and analytics reporting turned off',
                    'A managed PostgreSQL 18 database',
                    'A volume for `/var/lib/grafana`',
                    'A generated admin password and secret key',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and the volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the Grafana image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'No data source is set up. Add yours under Connections.',
                    'Grafana is published under the AGPL-3.0.',
                ],
            },
        ],
        steps: templateSteps(
            'Grafana',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional. Press Deploy and sign in as `admin`.',
        ),
        faq: [
            {
                q: 'How do I sign in?',
                a: 'Sign in as `admin` with `GF_SECURITY_ADMIN_PASSWORD` from the Grafana service’s variables. The password only applies on the first start, so change it later in Grafana’s profile page.',
            },
            {
                q: 'Can I add Prometheus?',
                a: 'Yes. Add Prometheus from the catalog to the same project, then add it in Grafana under Connections as `http://prometheus:9090`.',
            },
            existingProjectFaq('Grafana'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'glitchtip',
        metaTitle: 'Self-host GlitchTip with Postgres, HTTPS and backups',
        metaDescription:
            'Run GlitchTip on your own server from a launchroom template: error tracking for the Sentry SDKs with managed Postgres, HTTPS and daily backups.',
        label: 'GlitchTip',
        title: 'Self-host GlitchTip on your own server.',
        lead: 'Start GlitchTip from a template: launchroom runs it with a managed PostgreSQL database on your domain and backs it up every day. Your apps report their errors with the Sentry SDKs.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'glitchtip', subtitle: 'glitchtip 7.0', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Works with the Sentry SDKs',
                text: 'Install the Sentry SDK for your framework and give it the DSN of a GlitchTip project.',
            },
            {
                title: 'Connect on the canvas',
                text: 'Add the DSN once as an external service. Connected apps get `SENTRY_DSN`, `NEXT_PUBLIC_SENTRY_DSN` or `SENTRY_LARAVEL_DSN`.',
            },
            {
                title: 'Two services',
                text: 'GlitchTip and PostgreSQL get up to 512 MB of memory each. The queue and cache are in PostgreSQL too.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'GlitchTip 7 from the official image, pinned to a tested version',
                    'A managed PostgreSQL 18 for issues, events and accounts',
                    'A volume for uploaded source maps',
                    'A generated `SECRET_KEY`, separate for each environment',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and the volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the GlitchTip image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Registration closes after the first account, so register right after the first deploy.',
                    'GlitchTip deletes events after 90 days. `GLITCHTIP_RETENTION_DAYS` changes that.',
                    'GlitchTip sends email through your own provider, which you connect on the canvas.',
                    'GlitchTip is published under the MIT license.',
                ],
            },
        ],
        steps: templateSteps(
            'GlitchTip',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional but part of every DSN, so set it now if you have one. Press Deploy, then open the address and register.',
        ),
        faq: [
            {
                q: 'How much memory does GlitchTip need?',
                a: 'The template gives GlitchTip and its database up to 512 MB each. GlitchTip’s installation guide recommends 512 MB and names 256 MB as the minimum when it runs as a single service, as it does here.',
            },
            {
                q: 'Which apps can send errors to GlitchTip?',
                a: 'Apps with a Sentry SDK, such as Next.js, Laravel, Node.js, Django and Rails. The SDK gets the DSN of your GlitchTip project instead of one from Sentry.',
            },
            existingProjectFaq('GlitchTip'),
        ],
        docs: [
            { href: '/docs/observability/error-tracking', label: 'Track errors with GlitchTip' },
            templatesDoc,
            updatesDoc,
            backupsDoc,
        ],
    },
    {
        slug: 'gitea',
        metaTitle: 'Self-host Gitea with Postgres, HTTPS and backups',
        metaDescription:
            'Run Gitea on your own server from a launchroom template: Git hosting with PostgreSQL, HTTPS on your domain, daily backups and update checks.',
        label: 'Gitea',
        title: 'Self-host Gitea on your own server.',
        lead: 'Start Gitea from a template: launchroom creates Gitea with a PostgreSQL database, gives it HTTPS on your domain and backs up your repositories and the database every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'gitea', subtitle: 'gitea 28.2 (rootless)', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 17', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Clone URLs on your domain',
                text: 'Gitea uses the domain you enter in clone URLs and links.',
            },
            {
                title: 'Git over HTTPS',
                text: 'Clone and push over HTTPS. SSH is turned off.',
            },
            {
                title: 'First account is admin',
                text: 'The first account you register becomes the administrator.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Gitea from the rootless image, pinned to a tested version',
                    'A managed PostgreSQL 17 database',
                    'Volumes for `/var/lib/gitea` and `/etc/gitea`',
                    'A generated `GITEA__security__SECRET_KEY`',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and both volumes are backed up every day to your own S3 bucket, on one schedule.',
                    'launchroom checks the Gitea image for newer releases twice a day and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'Gitea',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'Enter the domain for your clone URLs, or leave it empty. Press Deploy and register your account right away.',
        ),
        faq: [
            {
                q: 'Is registration open?',
                a: 'Yes, so register your own account first: it becomes the administrator. To close sign-up, set `GITEA__service__DISABLE_REGISTRATION` to `true` in the Gitea service’s variables and deploy.',
            },
            {
                q: 'Can I push over SSH?',
                a: 'No. The template turns SSH off. Clone and push over HTTPS with a password or an access token.',
            },
            existingProjectFaq('Gitea'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'keycloak',
        metaTitle: 'Self-host Keycloak with Postgres, HTTPS and backups',
        metaDescription:
            'Run Keycloak on your own server from a launchroom template: single sign-on with PostgreSQL, HTTPS on your domain and daily backups.',
        label: 'Keycloak',
        title: 'Self-host Keycloak on your own server.',
        lead: 'Start Keycloak from a template: launchroom creates Keycloak with a PostgreSQL database for realms and users, gives it HTTPS on your domain and backs it up every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'keycloak', subtitle: 'keycloak 26.8', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Issuer on your domain',
                text: 'The domain you enter becomes the issuer URL your apps use for OpenID Connect.',
            },
            {
                title: 'Behind the edge proxy',
                text: 'Keycloak trusts the forwarded headers from launchroom’s edge, so redirects use HTTPS.',
            },
            {
                title: 'Realms in Postgres',
                text: 'Realms, clients and users live in a managed PostgreSQL 18 with daily backups.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Keycloak in production mode with 1.5 GB of memory',
                    'A managed PostgreSQL 18 database',
                    'A temporary `admin` account with a generated `KC_BOOTSTRAP_ADMIN_PASSWORD`',
                    'A health check on Keycloak’s management port',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database is backed up every day to your own S3 bucket. Keycloak has no volumes.',
                    'launchroom checks the Keycloak image for newer releases twice a day and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'Keycloak',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'Enter the domain for the issuer URL. Press Deploy. Keycloak prepares its configuration on every start, so starts take about a minute.',
        ),
        faq: [
            {
                q: 'How do I sign in?',
                a: 'Sign in as `admin` with `KC_BOOTSTRAP_ADMIN_PASSWORD` from the service’s variables. This admin is temporary by design: create a permanent admin in the master realm and delete it.',
            },
            {
                q: 'How much memory does Keycloak need?',
                a: 'Plan for 1.5 GB for Keycloak and 512 MB for the database.',
            },
            existingProjectFaq('Keycloak'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'pocketbase',
        metaTitle: 'Self-host PocketBase with HTTPS and daily backups',
        metaDescription:
            'Run PocketBase on your own server from a launchroom template: database, auth and files on a volume, with HTTPS on your domain and daily backups.',
        label: 'PocketBase',
        title: 'Self-host PocketBase on your own server.',
        lead: 'Start PocketBase from a template: launchroom runs PocketBase with its SQLite database on a volume, gives it HTTPS on your domain and backs it up every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'pocketbase', subtitle: 'pocketbase 0.40', kind: 'image', note: 'Public at your domain' },
            ],
        },
        facts: [
            {
                title: 'One service',
                text: 'Database, users, files and the admin UI run in one container.',
            },
            {
                title: 'Data on a volume',
                text: 'The SQLite database and uploaded files live on the `/pb_data` volume.',
            },
            {
                title: 'Superuser on first visit',
                text: 'Open `/_/` on your address to create the superuser.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'PocketBase from the community image by muchobien, pinned to a tested version',
                    'A volume for `/pb_data`',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket. SQLite writes its files in place, so set the volume to Pauses while reading in the service’s Settings → Backups.',
                    'launchroom checks the image for newer releases twice a day and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'PocketBase',
            'Any Linux server with Docker. A small VPS is enough.',
            'The domain is optional. Press Deploy, then open `/_/` on the address to create the superuser.',
        ),
        faq: [
            {
                q: 'Is this the official image?',
                a: 'No. PocketBase publishes a binary, and the template runs the community image by muchobien.',
            },
            existingProjectFaq('PocketBase'),
            {
                q: 'How do I restore a backup?',
                a: 'Restore the volume from the service’s Settings → Backups. PocketBase keeps everything on that volume.',
            },
        ],
        docs: [templatesDoc, backupsDoc, { href: '/docs/databases/restore-and-disaster-recovery', label: 'Restore' }],
    },
    {
        slug: 'metabase',
        metaTitle: 'Self-host Metabase with Postgres, HTTPS and backups',
        metaDescription:
            'Run Metabase on your own server from a launchroom template: Metabase with a PostgreSQL application database, HTTPS on your domain and daily backups.',
        label: 'Metabase',
        title: 'Self-host Metabase on your own server.',
        lead: 'Start Metabase from a template: launchroom creates Metabase with a PostgreSQL database for its own settings, gives it HTTPS on your domain and backs it up every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'metabase', subtitle: 'metabase 0.64', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 17', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Settings in Postgres',
                text: 'Questions, dashboards and users live in a managed PostgreSQL 17.',
            },
            {
                title: 'Sized for Metabase',
                text: 'Metabase gets 2 CPUs and 2 GB of memory.',
            },
            {
                title: 'Your data stays where it is',
                text: 'Connect the databases you want to explore from inside Metabase.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Metabase from the official image, pinned to a tested version',
                    'A managed PostgreSQL 17 as Metabase’s application database',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, Metabase’s own database is backed up every day to your own S3 bucket. The data sources you connect aren’t part of this backup.',
                    'launchroom checks the Metabase image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: ['Metabase is published under the AGPL-3.0.'],
            },
        ],
        steps: templateSteps(
            'Metabase',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional. Press Deploy, then open the address to set up Metabase.',
        ),
        faq: [
            {
                q: 'How much memory does Metabase need?',
                a: 'The template gives Metabase 2 GB and its database 512 MB.',
            },
            existingProjectFaq('Metabase'),
            {
                q: 'Are my connected databases backed up?',
                a: 'Not by this template. Managed databases in launchroom have their own daily backups.',
            },
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'odoo',
        metaTitle: 'Self-host Odoo Community with Postgres and backups',
        metaDescription:
            'Run Odoo Community Edition on your own server from a launchroom template: Odoo with PostgreSQL, HTTPS on your domain and daily backups.',
        label: 'Odoo',
        title: 'Self-host Odoo on your own server.',
        lead: 'Start Odoo Community Edition from a template: launchroom creates Odoo with a PostgreSQL database for your company, gives it HTTPS on your domain and backs up the database and attachments every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'odoo', subtitle: 'odoo 20.0', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'One company database',
                text: 'Odoo sets up its database on the first start. The database manager is turned off.',
            },
            {
                title: 'Attachments on a volume',
                text: 'Files attached in Odoo live on the `/var/lib/odoo` volume and are backed up with it.',
            },
            {
                title: 'Pick your apps',
                text: 'Install CRM, sales, invoicing, inventory and other apps from the Apps menu after you sign in.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Odoo 20 Community Edition with 2 GB of memory, in proxy mode',
                    'A managed PostgreSQL 18 database',
                    'A volume for `/var/lib/odoo`',
                    'An `admin` account with a generated `ODOO_ADMIN_PASSWORD`',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Back up and restore the company database through launchroom’s Postgres backups. Once backup storage is connected, the database and the volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the Odoo image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: ['Odoo Community Edition is published under the LGPL-3.0.'],
            },
        ],
        steps: templateSteps(
            'Odoo',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional. Press Deploy. The first start prepares the database and takes a few minutes.',
        ),
        faq: [
            {
                q: 'How do I sign in?',
                a: 'Sign in as `admin` with `ODOO_ADMIN_PASSWORD` from the Odoo service’s variables.',
            },
            {
                q: 'How much memory does Odoo need?',
                a: 'Plan for 2 GB for Odoo and 512 MB for the database.',
            },
            existingProjectFaq('Odoo'),
        ],
        docs: [
            templatesDoc,
            backupsDoc,
            { href: '/docs/databases/point-in-time-recovery', label: 'Point-in-time recovery' },
        ],
    },
    {
        slug: 'langfuse',
        metaTitle: 'Self-host Langfuse with ClickHouse, Postgres and backups',
        metaDescription:
            'Run Langfuse v4 on your own server from a launchroom template: web app, worker, PostgreSQL, ClickHouse, Redis and S3 storage, with daily backups.',
        label: 'Langfuse',
        title: 'Self-host Langfuse on your own server.',
        lead: 'Start Langfuse from a template: launchroom creates Langfuse v4 with its worker, PostgreSQL, ClickHouse, Redis and S3-compatible storage, creates your first project and backs up the data every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'langfuse', subtitle: 'langfuse 4.94', kind: 'image', note: 'Public at your domain' },
                { name: 'worker', subtitle: 'langfuse-worker 4.94', kind: 'worker' },
                { name: 'storage', subtitle: 'versitygw 1.11', kind: 'image', note: 'Raw events on a volume' },
                { name: 'events', subtitle: 'ClickHouse 26.8', kind: 'database', note: 'Backed up daily' },
                { name: 'db', subtitle: 'PostgreSQL 18', kind: 'database', note: 'Backed up daily' },
                { name: 'cache', subtitle: 'Redis 7', kind: 'database' },
            ],
        },
        facts: [
            {
                title: 'Ready to receive traces',
                text: 'The first organization, project and API keys are created on the first start.',
            },
            {
                title: 'Keys reach your app',
                text: 'Connect an app to Langfuse on the canvas and it gets `LANGFUSE_HOST`, `LANGFUSE_PUBLIC_KEY` and `LANGFUSE_SECRET_KEY`.',
            },
            {
                title: 'Sign-up closed',
                text: 'You sign in with the email you entered and invite your team from the organization settings.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'The Langfuse web app with 2 GB of memory and its worker with 1 GB',
                    'A managed ClickHouse 26.8 for traces with 2 CPUs and 4 GB',
                    'A managed PostgreSQL 18 and Redis 7',
                    'A private S3-compatible storage service for raw events, with a volume',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, PostgreSQL, ClickHouse, Redis and the storage volume are backed up every day to your own S3 bucket.',
                    'launchroom checks the Langfuse images for newer releases twice a day and updates with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Storage stays on the private network, so images and files attached to traces don’t work. To use them, give the storage service a domain and set `LANGFUSE_S3_MEDIA_UPLOAD_ENDPOINT` on Langfuse to it.',
                    'Langfuse is published under the MIT licence.',
                ],
            },
        ],
        steps: templateSteps(
            'Langfuse',
            'Any Linux server with Docker and at least 8 GB of memory, more for production traffic.',
            'Enter your email for the first account and, optionally, the domain your SDKs send traces to. Press Deploy. The first start runs migrations and takes a few minutes.',
        ),
        faq: [
            {
                q: 'How much memory does Langfuse need?',
                a: 'Plan for 6 GB. ClickHouse may use up to 4 GB. For production traffic Langfuse suggests 8 GB, set in its Settings → Resources.',
            },
            {
                q: 'How do I sign in?',
                a: 'Sign in with the email you entered. The password is `LANGFUSE_INIT_USER_PASSWORD` in the Langfuse service’s variables, next to the first project’s API keys.',
            },
            existingProjectFaq('Langfuse'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'meilisearch',
        metaTitle: 'Self-host Meilisearch with HTTPS and daily backups',
        metaDescription:
            'Run Meilisearch on your own server from a launchroom template: production mode, a generated master key, HTTPS on your domain and daily backups.',
        label: 'Meilisearch',
        title: 'Self-host Meilisearch on your own server.',
        lead: 'Start Meilisearch from a template: launchroom runs Meilisearch in production mode, generates its master key, gives it HTTPS on your domain and backs up its data every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'meilisearch', subtitle: 'meilisearch 1.55', kind: 'image', note: 'Public at your domain' },
            ],
        },
        facts: [
            {
                title: 'Master key generated',
                text: '`MEILI_MASTER_KEY` is generated per environment. Use it to create search keys for your apps.',
            },
            {
                title: 'Production mode',
                text: 'Meilisearch runs with `MEILI_ENV=production` and analytics turned off.',
            },
            {
                title: 'Indexes on a volume',
                text: 'Indexes live on the `/meili_data` volume and are backed up with it.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Meilisearch from the official `getmeili/meilisearch` image, pinned to a tested version',
                    'A volume for `/meili_data`',
                    'An HTTPS address for the API, or your own domain',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket.',
                    'launchroom checks the image for newer releases twice a day and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'Meilisearch',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional. Press Deploy, then create search keys with the master key.',
        ),
        faq: [
            {
                q: 'Where is the master key?',
                a: 'In the Meilisearch service’s variables as `MEILI_MASTER_KEY`. Keep it on your servers and give apps search keys instead.',
            },
            existingProjectFaq('Meilisearch'),
            {
                q: 'Are the indexes backed up?',
                a: 'Yes. Once backup storage is connected, the `/meili_data` volume is backed up every day.',
            },
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'elasticsearch',
        metaTitle: 'Self-host Elasticsearch and Kibana with backups',
        metaDescription:
            'Run Elasticsearch and Kibana on your own server from a launchroom template: a private search node, Kibana on your domain and daily backups.',
        label: 'Elasticsearch',
        title: 'Self-host Elasticsearch on your own server.',
        lead: 'Start Elasticsearch from a template: launchroom runs a single Elasticsearch node on the private network with Kibana on your domain, generates its passwords and keys and backs up the data every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'kibana', subtitle: 'kibana 9.5', kind: 'image', note: 'Public at your domain' },
                {
                    name: 'elasticsearch',
                    subtitle: 'elasticsearch 9.5',
                    kind: 'image',
                    note: 'Private, backed up daily',
                },
            ],
        },
        facts: [
            {
                title: 'Search stays private',
                text: 'Elasticsearch is only on the private network. Kibana is the public address.',
            },
            {
                title: 'URL reaches your app',
                text: 'Connect an app to Elasticsearch on the canvas and it gets `ELASTICSEARCH_URL` with credentials.',
            },
            {
                title: 'Passwords generated',
                text: 'The `elastic` and `kibana_system` passwords and Kibana’s encryption keys are generated per environment.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'A single Elasticsearch node with a 1 GB heap and a 2 GB memory limit',
                    'Kibana with 1.5 GB of memory',
                    'A volume for Elasticsearch’s data',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the data volume is backed up every day to your own S3 bucket.',
                    'launchroom checks both images for newer releases twice a day and updates with a backup first.',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Memory-mapped index files are off, because launchroom can’t raise the server’s `vm.max_map_count`. Indexing and search work as usual, a little slower on large indices.',
                    'Elasticsearch is published under the Elastic License 2.0.',
                ],
            },
        ],
        steps: templateSteps(
            'Elasticsearch',
            'Any Linux server with Docker and at least 4 GB of memory.',
            'The domain is Kibana’s address and is optional. Press Deploy and sign in to Kibana as `elastic`.',
        ),
        faq: [
            {
                q: 'How much memory does Elasticsearch need?',
                a: 'Plan for 3 GB. To give Elasticsearch more, raise `ES_JAVA_OPTS` and its memory limit together.',
            },
            {
                q: 'How do I sign in to Kibana?',
                a: 'Sign in as `elastic` with `KIBANA_ELASTIC_PASSWORD` from the service’s variables.',
            },
            existingProjectFaq('Elasticsearch'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'prometheus',
        metaTitle: 'Self-host Prometheus with HTTPS and daily backups',
        metaDescription:
            'Run Prometheus on your own server from a launchroom template: 15 days of metrics, remote write, HTTPS on your domain and daily backups.',
        label: 'Prometheus',
        title: 'Self-host Prometheus on your own server.',
        lead: 'Start Prometheus from a template: launchroom runs Prometheus with 15 days of retention and remote write turned on, keeps its data on a volume and backs it up every day.',
        visual: {
            kind: 'stack',
            services: [{ name: 'prometheus', subtitle: 'prometheus 3.16', kind: 'image', note: 'Backed up daily' }],
        },
        facts: [
            {
                title: 'Scrape and receive',
                text: 'Prometheus scrapes your services on a schedule and accepts metrics pushed with remote write.',
            },
            {
                title: 'Config in the service settings',
                text: 'Edit `/etc/prometheus/prometheus.yml` in the service’s settings to add scrape targets such as `web:3000`.',
            },
            {
                title: 'Grafana next door',
                text: 'Grafana in the same project reaches Prometheus at `http://prometheus:9090`.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Prometheus with 1 GB of memory and a config file that scrapes Prometheus itself',
                    'A volume for `/prometheus` with 15 days of metrics',
                    '`PROMETHEUS_URL` for every service you connect to it',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket.',
                    'launchroom checks the image for newer releases twice a day and updates it with a backup first.',
                ],
            },
            {
                title: 'Keep it private',
                body: [
                    'Prometheus has no sign-in of its own. Turn on Only team members under Project settings → Environments, or remove its domain and reach it from Grafana.',
                ],
            },
        ],
        steps: templateSteps(
            'Prometheus',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is optional. Press Deploy, then edit the config file to add your services.',
        ),
        faq: [
            {
                q: 'How do I add scrape targets?',
                a: 'Edit the config file in the Prometheus service’s settings and add your services by name and port, for example `web:3000`. Deploy to apply it.',
            },
            {
                q: 'Can I use it with Grafana?',
                a: 'Yes. Add Grafana from the catalog to the same project and add `http://prometheus:9090` as a data source.',
            },
            existingProjectFaq('Prometheus'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'listmonk',
        metaTitle: 'Self-host Listmonk with Postgres, HTTPS and backups',
        metaDescription:
            'Run Listmonk on your own server from a launchroom template: newsletters and mailing lists with PostgreSQL, HTTPS on your domain and daily backups.',
        label: 'Listmonk',
        title: 'Self-host Listmonk on your own server.',
        lead: 'Start Listmonk from a template: launchroom creates Listmonk with a PostgreSQL database, gives it HTTPS on your domain and backs up subscribers, campaigns and uploads every day.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'listmonk', subtitle: 'listmonk 6.2', kind: 'image', note: 'Public at your domain' },
                { name: 'db', subtitle: 'PostgreSQL 17', kind: 'database', note: 'Backed up daily' },
            ],
        },
        facts: [
            {
                title: 'Installs and upgrades itself',
                text: 'The start command installs Listmonk’s schema on the first start and upgrades it after an update.',
            },
            {
                title: 'Links on your domain',
                text: 'Subscribers open links and unsubscribe at the domain you enter.',
            },
            {
                title: 'Your mail provider',
                text: 'Listmonk sends through the SMTP provider you add under Settings → SMTP.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Listmonk from the official image, pinned to a tested version',
                    'A managed PostgreSQL 17 database',
                    'A volume for `/listmonk/uploads`',
                    'An `admin` account with a generated `LISTMONK_ADMIN_PASSWORD`',
                ],
            },
            {
                title: 'Before you send',
                points: [
                    'Add your SMTP provider under Settings → SMTP.',
                    'Set Settings → General → Root URL to the service’s address, so links in mails point to it.',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the database and the uploads volume are backed up every day to your own S3 bucket. launchroom checks the image for newer releases and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'Listmonk',
            'Any Linux server with Docker. A small VPS is enough.',
            'Enter the domain your subscribers will see, or leave it empty. Press Deploy and sign in as `admin`.',
        ),
        faq: [
            {
                q: 'How do I sign in?',
                a: 'Sign in as `admin` with `LISTMONK_ADMIN_PASSWORD` from the Listmonk service’s variables.',
            },
            {
                q: 'Does launchroom send the email?',
                a: 'No. Listmonk sends through the SMTP provider you configure.',
            },
            existingProjectFaq('Listmonk'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'rabbitmq',
        metaTitle: 'Self-host RabbitMQ with the management UI and backups',
        metaDescription:
            'Run RabbitMQ on your own server from a launchroom template: a private AMQP broker, the management UI on your domain and daily backups.',
        label: 'RabbitMQ',
        title: 'Self-host RabbitMQ on your own server.',
        lead: 'Start RabbitMQ from a template: launchroom runs a RabbitMQ node with the management UI on your domain, keeps AMQP on the private network and backs up the broker’s data every day.',
        visual: {
            kind: 'stack',
            services: [
                {
                    name: 'rabbitmq',
                    subtitle: 'rabbitmq 4.4 (management)',
                    kind: 'image',
                    note: 'Management UI public',
                },
            ],
        },
        facts: [
            {
                title: 'AMQP stays private',
                text: 'Your services reach the broker as `rabbitmq:5672`. Only the management UI is public.',
            },
            {
                title: 'URL reaches your app',
                text: 'Connect a service to RabbitMQ on the canvas and it gets `RABBITMQ_URL`.',
            },
            {
                title: 'Survives host changes',
                text: 'The node name is fixed to `rabbit@localhost`, so its data stays readable when the host name changes.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'RabbitMQ with the management plugin and 1 GB of memory',
                    'A volume for `/var/lib/rabbitmq`',
                    'An `admin` user with a generated `RABBITMQ_DEFAULT_PASS`',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket. launchroom checks the image for newer releases and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'RabbitMQ',
            'Any Linux server with Docker, for example a VPS with 2 vCPU and 4 GB of memory.',
            'The domain is for the management UI and is optional. Press Deploy and connect your services on the canvas.',
        ),
        faq: [
            {
                q: 'How do I sign in to the management UI?',
                a: 'Sign in as `admin` with `RABBITMQ_DEFAULT_PASS` from the service’s variables.',
            },
            {
                q: 'How do I give RabbitMQ more memory?',
                a: 'Raise the limit in Settings → Resources and the matching value in `/etc/rabbitmq/conf.d/90-launchroom.conf` together.',
            },
            existingProjectFaq('RabbitMQ'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'appsmith',
        metaTitle: 'Self-host Appsmith with HTTPS and daily backups',
        metaDescription:
            'Run Appsmith Community Edition on your own server from a launchroom template: internal tools on your domain, generated keys and daily backups.',
        label: 'Appsmith',
        title: 'Self-host Appsmith on your own server.',
        lead: 'Start Appsmith Community Edition from a template: launchroom runs Appsmith with its data on a volume, generates its encryption keys, gives it HTTPS on your domain and backs it up every day.',
        visual: {
            kind: 'stack',
            services: [{ name: 'appsmith', subtitle: 'appsmith-ce 2.7', kind: 'image', note: 'Public at your domain' }],
        },
        facts: [
            {
                title: 'One container',
                text: 'Appsmith keeps its own MongoDB and Redis inside the container, with their data on a volume.',
            },
            {
                title: 'Consistent backups',
                text: 'The volume backup pauses Appsmith for a moment while the volume is read.',
            },
            {
                title: 'Keys generated',
                text: '`APPSMITH_ENCRYPTION_PASSWORD` and `APPSMITH_ENCRYPTION_SALT` are generated per environment.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'Appsmith Community Edition with 4 GB of memory and telemetry turned off',
                    'A volume for `/appsmith-stacks` with its data and configuration',
                    'An HTTPS address, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups and updates',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket. launchroom checks the image for newer releases and updates it with a backup first.',
                ],
            },
        ],
        steps: templateSteps(
            'Appsmith',
            'Any Linux server with Docker and at least 8 GB of memory, so Appsmith has room next to launchroom.',
            'The domain is optional. Press Deploy. The first start takes up to 5 minutes.',
        ),
        faq: [
            {
                q: 'How much memory does Appsmith need?',
                a: 'Plan for 4 GB. The template sets that as Appsmith’s memory limit.',
            },
            {
                q: 'How do I create the administrator?',
                a: 'Open the address right after the deploy and create the administrator account. Then turn off sign-up in Admin settings under Authentication and invite your team.',
            },
            existingProjectFaq('Appsmith'),
        ],
        docs: [templatesDoc, updatesDoc, backupsDoc],
    },
    {
        slug: 'pgvector',
        metaTitle: 'Self-host Postgres with pgvector and backups',
        metaDescription:
            'Run PostgreSQL 18 with pgvector on your own server from a launchroom template: a managed database for embeddings with daily backups.',
        label: 'pgvector',
        title: 'Self-host Postgres with pgvector.',
        lead: 'Start a managed PostgreSQL 18 with the pgvector extension built in, for embeddings and similarity search. Backups and point-in-time recovery work like any other Postgres in launchroom.',
        visual: {
            kind: 'stack',
            services: [{ name: 'db', subtitle: 'PostgreSQL 18 + pgvector', kind: 'database', note: 'Backed up daily' }],
        },
        facts: [
            {
                title: 'A managed database',
                text: 'The database is private. Connect an app on the canvas to hand it `DATABASE_URL`.',
            },
            {
                title: 'One line to enable',
                text: 'Run `CREATE EXTENSION vector` once in the database.',
            },
            {
                title: 'Point-in-time recovery',
                text: 'Restore the database to any second of the retention window once it is turned on.',
            },
        ],
        sections: [
            {
                title: 'Backups',
                body: [
                    'Once backup storage is connected, the database is backed up every day with `pg_dump` to your own S3 bucket. Every week launchroom restores the newest backup into a throwaway container to check it.',
                ],
            },
        ],
        steps: templateSteps(
            'Postgres with pgvector',
            'Any Linux server with Docker.',
            'The template has no inputs. Press Deploy, connect your app and run `CREATE EXTENSION vector`.',
        ),
        faq: [
            {
                q: 'Can I add pgvector to a project I already have?',
                a: 'Yes. On the project’s canvas, choose Add, then From the catalog, and pick Postgres with pgvector. Connect your app to it and deploy.',
            },
            {
                q: 'Can I reach the database from outside?',
                a: 'The database has no public address. Your apps on the canvas reach it on the private network.',
            },
            {
                q: 'Does a Compose file with `pgvector/pgvector` work too?',
                a: 'Yes. A Compose import turns that image into a managed Postgres with pgvector.',
            },
        ],
        docs: [templatesDoc, { href: '/docs/databases/managed-databases', label: 'Managed databases' }, backupsDoc],
    },
    {
        slug: 'anubis',
        metaTitle: 'Self-host Anubis to keep AI scrapers off your app',
        metaDescription:
            'Put Anubis in front of an app on your own server with a launchroom template: a proof-of-work check for browsers that keeps mass scrapers away.',
        label: 'Anubis',
        title: 'Protect your app with Anubis.',
        lead: 'Anubis is a small proxy that asks browsers to solve a short proof-of-work check before they reach your app. People pass once, mass scrapers give up. Add it next to the service it protects.',
        visual: {
            kind: 'stack',
            services: [
                { name: 'anubis', subtitle: 'anubis 1.28', kind: 'image', note: 'Public at your domain' },
                { name: 'web', subtitle: 'Your app', kind: 'app', note: 'Private behind Anubis' },
            ],
        },
        facts: [
            {
                title: 'Protects another service',
                text: 'Anubis isn’t an app of its own. It forwards passed visitors to a service on the same canvas.',
            },
            {
                title: 'Checks survive restarts',
                text: 'Its signing key is generated once per environment, so visitors who passed stay passed.',
            },
            {
                title: 'Small footprint',
                text: 'Anubis runs with 256 MB of memory and keeps no data.',
            },
        ],
        sections: [
            {
                title: 'How to put it in front of an app',
                points: [
                    'Open the canvas of the project with the app, choose Add, then From the catalog, and pick Anubis.',
                    'Enter the app’s private address: its name on the canvas and its port, for example `http://web:3000`.',
                    'Move the app’s domain to Anubis and remove the app’s own public address, so nobody can go around it.',
                ],
            },
            {
                title: 'Where it doesn’t fit',
                points: [
                    'Apps that rely on WebSockets',
                    'APIs and webhooks that other programs call, since they can’t solve the check',
                ],
            },
            {
                title: 'Good to know',
                points: [
                    'Anubis is published under the MIT licence.',
                    'Anubis keeps no data, so there is nothing to back up.',
                ],
            },
        ],
        steps: {
            title: 'Add Anubis',
            items: [
                {
                    title: 'Install launchroom on a server',
                    body: 'Any Linux server with Docker, with the app you want to protect.',
                    code: INSTALL,
                },
                {
                    title: 'Add it from the catalog',
                    body: 'On the canvas of the project it protects, choose Add, then From the catalog, and pick Anubis.',
                },
                {
                    title: 'Point it at your app and deploy',
                    body: 'Enter the app’s private address, move the domain to Anubis and deploy.',
                },
            ],
        },
        faq: [
            {
                q: 'Can I start Anubis as its own project?',
                a: 'It needs a service to protect, so add it to the project of that service.',
            },
            {
                q: 'What address do I enter?',
                a: 'The app’s name on the canvas and its port, for example `http://web:3000`.',
            },
            {
                q: 'Will my API clients still work?',
                a: 'Programs can’t solve the proof-of-work check. Keep APIs and webhooks on an address that doesn’t go through Anubis.',
            },
        ],
        docs: [templatesDoc, { href: '/docs/projects/domains-and-tls', label: 'Domains and TLS' }],
    },
    {
        slug: 'postgis',
        metaTitle: 'Self-host Postgres with PostGIS and backups',
        metaDescription:
            'Run PostgreSQL 18 with PostGIS on your own server from a launchroom template: a managed database for map and location data with daily backups.',
        label: 'PostGIS',
        title: 'Self-host Postgres with PostGIS.',
        lead: 'Start a managed PostgreSQL 18 with PostGIS built in, for geometry, distances and map data. Backups and point-in-time recovery work like any other Postgres in launchroom.',
        visual: {
            kind: 'stack',
            services: [{ name: 'db', subtitle: 'PostgreSQL 18 + PostGIS', kind: 'database', note: 'Backed up daily' }],
        },
        facts: [
            {
                title: 'A managed database',
                text: 'The database is private. Connect an app on the canvas to hand it `DATABASE_URL`.',
            },
            {
                title: 'One line to enable',
                text: 'Run `CREATE EXTENSION postgis` once in the database.',
            },
            {
                title: 'x86 servers only',
                text: 'The official PostGIS image runs on amd64 servers.',
            },
        ],
        sections: [
            {
                title: 'Backups',
                body: [
                    'Once backup storage is connected, the database is backed up every day with `pg_dump` to your own S3 bucket. Turn on point-in-time recovery to restore it to any second of the retention window.',
                ],
            },
        ],
        steps: templateSteps(
            'Postgres with PostGIS',
            'Any Linux server with Docker on x86 (amd64).',
            'The template has no inputs. Press Deploy, connect your app and run `CREATE EXTENSION postgis`.',
        ),
        faq: [
            {
                q: 'Does it run on ARM servers?',
                a: 'No. The official PostGIS image runs on x86 (amd64) servers only.',
            },
            {
                q: 'Can I add PostGIS to a project I already have?',
                a: 'Yes. On the project’s canvas, choose Add, then From the catalog, and pick Postgres with PostGIS.',
            },
            {
                q: 'Does a Compose file with `postgis/postgis` work too?',
                a: 'Yes. A Compose import turns that image into a managed Postgres with PostGIS.',
            },
        ],
        docs: [
            templatesDoc,
            { href: '/docs/databases/managed-databases', label: 'Managed databases' },
            { href: '/docs/databases/point-in-time-recovery', label: 'Point-in-time recovery' },
        ],
    },
    {
        slug: 's3-storage',
        metaTitle: 'Self-host S3-compatible storage with versitygw',
        metaDescription:
            'Run S3-compatible object storage on your own server from a launchroom template: versitygw over a folder on a volume, with daily backups.',
        label: 'S3 storage',
        title: 'Self-host S3-compatible storage.',
        lead: 'Start versitygw from a template: an S3 gateway in front of a plain folder on a volume, for uploads, backups and static files. launchroom generates the access key and backs up the volume every day.',
        visual: {
            kind: 'stack',
            services: [{ name: 'storage', subtitle: 'versitygw 1.9', kind: 'image', note: 'Public at your domain' }],
        },
        facts: [
            {
                title: 'Plain files',
                text: 'Buckets are folders on the `/data` volume.',
            },
            {
                title: 'Keys generated',
                text: '`ROOT_ACCESS_KEY` and `ROOT_SECRET_KEY` are generated and stored in the service’s variables.',
            },
            {
                title: 'Your endpoint',
                text: 'The domain you enter becomes the S3 endpoint.',
            },
        ],
        sections: [
            {
                title: 'What the template creates',
                points: [
                    'versitygw with its POSIX backend on `/data`',
                    'A volume for the bucket files',
                    'An HTTPS endpoint, or your own domain if you enter one',
                ],
            },
            {
                title: 'Backups',
                body: [
                    'Once backup storage is connected, the volume is backed up every day to your own S3 bucket. Keep launchroom’s backups in a bucket somewhere else, not on this server.',
                ],
            },
        ],
        steps: templateSteps(
            'S3 storage (versitygw)',
            'Any Linux server with Docker and the disk space your files need.',
            'Enter the domain for the S3 endpoint, or leave it empty. Press Deploy and copy the keys from the service’s variables.',
        ),
        faq: [
            {
                q: 'Where are the access keys?',
                a: 'In the service’s variables as `ROOT_ACCESS_KEY` and `ROOT_SECRET_KEY`.',
            },
            existingProjectFaq('S3 storage (versitygw)'),
            {
                q: 'Is there another way to add storage?',
                a: 'launchroom also has its own bucket service. The Buckets docs explain it.',
            },
        ],
        docs: [templatesDoc, { href: '/docs/databases/buckets', label: 'Buckets' }, backupsDoc],
    },
];
