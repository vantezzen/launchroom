import { BackupStage, PointInTimeStage } from '@/components/marketing/feature-visuals';
import { ConnectMoment } from '@/components/marketing/moments';
import { RecoveryCard } from '@/components/marketing/visuals';
import { FactGrid, FeatureFooter, FeatureHero, type FeatureFaq } from '@/components/marketing/feature-page';
import { FeatureRow, Section } from '@/components/marketing/section';
import { Screenshot } from '@/components/screenshot';
import { featureMetadata } from '@/lib/feature-metadata';

export const metadata = featureMetadata(
    '/features/databases',
    'Managed PostgreSQL and databases, self-hosted',
    'Run PostgreSQL, MySQL, Redis, MongoDB and more on your own server. Daily encrypted backups, weekly restore tests and point-in-time recovery included.',
);

const faq: FeatureFaq[] = [
    {
        q: 'How much data can I lose?',
        a: 'With daily backups, up to a day. PostgreSQL can also ship its changes every 30 seconds, which brings a loss down to about a minute, also when the whole server is gone. You turn this on for each database.',
        more: { href: '/docs/databases/point-in-time-recovery', text: 'Point-in-time recovery' },
    },
    {
        q: 'What does launchroom manage, and what do I do?',
        a: 'launchroom creates the password, connects your apps, runs the backups and tests them. You connect S3-compatible storage for the backups once, and decide about major version upgrades and larger servers.',
        more: { href: '/docs/databases/managed-databases', text: 'Managed databases' },
    },
    {
        q: 'Where are the backups stored?',
        a: 'At the S3-compatible provider you choose, for example Cloudflare R2, Hetzner Object Storage, Backblaze B2 or Amazon S3. They are encrypted on your server first, so the provider can’t read them. The recovery kit holds the key. Keep it outside the server.',
        more: { href: '/docs/databases/backups', text: 'Backups' },
    },
    {
        q: 'Is there automatic failover to a second database?',
        a: 'No. Each database runs on one server. If that server fails, you restore the database on another one from its latest backup.',
        more: { href: '/docs/servers/replace-a-server', text: 'Replace a server' },
    },
    {
        q: 'Can I bring my existing database?',
        a: 'Yes. Import a dump, or let launchroom import a whole project with its database from Heroku, Railway, Supabase and other platforms.',
        more: { href: '/migrate', text: 'Move to launchroom' },
    },
    {
        q: 'How do I upgrade to a new major version?',
        a: 'launchroom starts the new version next to the old one, copies the data and checks the row counts. Your apps stop for a short time, and you can go back for 7 days.',
        more: { href: '/docs/databases/upgrades', text: 'Upgrades' },
    },
];

export default function Page() {
    return (
        <>
            <FeatureHero
                label="Databases and backups"
                title="Managed databases on your own server."
                lead="PostgreSQL, MySQL, Redis and more, with daily backups and a way back when something goes wrong."
                docsHref="/docs/databases/managed-databases"
                framed={false}
                visual={<PointInTimeStage />}
            />
            <Section tone="frame" labelledBy="connect-title">
                <FeatureRow
                    id="connect-title"
                    label="Managed databases"
                    title="Add a database and it’s connected."
                    wide
                    visual={<ConnectMoment />}
                    points={[
                        'PostgreSQL, MySQL, MariaDB and MongoDB',
                        'Redis, Valkey, ClickHouse and Meilisearch',
                        'The data survives every deploy',
                    ]}
                    more={{ href: '/docs/databases/managed-databases', text: 'Managed databases' }}
                >
                    launchroom creates the password and gives your app the address. You don’t copy anything into a
                    config file.
                </FeatureRow>
            </Section>
            <Section labelledBy="backup-title">
                <FeatureRow
                    id="backup-title"
                    label="Backups"
                    title="Daily backups, tested every week."
                    wide
                    visual={<BackupStage />}
                    points={[
                        'Encrypted on your server before the upload',
                        'Stored at any S3-compatible provider you choose',
                        'On for production databases once storage is connected',
                    ]}
                    more={{ href: '/docs/databases/backups', text: 'Backups' }}
                >
                    launchroom restores the newest backup every week and tells you if that fails.
                </FeatureRow>
            </Section>
            <Section tone="frame" labelledBy="pitr-title">
                <FeatureRow
                    id="pitr-title"
                    label="Point-in-time recovery"
                    title="Restore PostgreSQL to any second."
                    reverse
                    visual={
                        <Screenshot
                            id="pitr"
                            caption={false}
                            region={{ x: 579, y: 360, width: 778, height: 304 }}
                            sizes="(min-width: 1024px) 700px, 100vw"
                        />
                    }
                    points={[
                        'Changes are stored every 30 seconds',
                        'Go back up to 35 days',
                        'You turn it on for each database',
                    ]}
                    more={{ href: '/docs/databases/point-in-time-recovery', text: 'Point-in-time recovery' }}
                >
                    Pick the moment before the mistake. launchroom restores it as a second database, so you can look at
                    the data before you switch.
                </FeatureRow>
            </Section>
            <Section labelledBy="recovery-title">
                <FeatureRow
                    id="recovery-title"
                    label="Disaster recovery"
                    title="Recovery after a server failure."
                    visual={<RecoveryCard />}
                    points={[
                        'The recovery kit holds what a new server needs',
                        'With daily backups you can lose up to a day of data',
                        'With point-in-time recovery it is about a minute',
                    ]}
                    more={{
                        href: '/docs/databases/restore-and-disaster-recovery',
                        text: 'Restore and disaster recovery',
                    }}
                >
                    Run the installer with --restore on a new server. A checklist takes you through bringing back your
                    apps, databases and files.
                </FeatureRow>
            </Section>
            <Section tone="frame" labelledBy="data-title">
                <FeatureRow
                    id="data-title"
                    label="Data tab"
                    title="Look at your data in the browser."
                    reverse
                    visual={
                        <Screenshot
                            id="database-data"
                            caption={false}
                            sizes="(min-width: 1024px) 1400px, 200vw"
                            region={{ x: 745, y: 300, width: 668, height: 608 }}
                        />
                    }
                    points={['Read-only until you allow changes', 'Changes are recorded in the audit log']}
                    more={{ href: '/docs/observability/console-and-data', text: 'Console and data' }}
                >
                    Browse tables and run queries without a database client.
                </FeatureRow>
            </Section>
            <Section labelledBy="facts-title">
                <h2 id="facts-title" className="sr-only">
                    Details
                </h2>
                <FactGrid
                    facts={[
                        {
                            title: 'Copies for previews',
                            text: 'Each pull request gets its own database, empty or copied from staging.',
                        },
                        {
                            title: 'Major upgrades',
                            text: 'The old version stays for 7 days in case you need to go back.',
                        },
                        {
                            title: 'Final backups',
                            text: 'Deleting a database with backups takes one last backup first.',
                        },
                        { title: 'Volumes too', text: 'Files of your apps are backed up as well.' },
                        {
                            title: 'Import',
                            text: 'Bring a dump, or a whole project with its database from another platform.',
                        },
                        { title: 'Alerts', text: 'A failed or missing backup sends an alert.' },
                    ]}
                />
            </Section>
            <FeatureFooter current="/features/databases" faq={faq} />
        </>
    );
}
