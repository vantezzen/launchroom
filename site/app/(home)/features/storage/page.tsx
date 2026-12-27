import { Screenshot } from '@/components/screenshot';
import { FeatureFooter, FeatureHero, type FeatureFaq } from '@/components/marketing/feature-page';
import { MoreLink, Section, SectionHeading } from '@/components/marketing/section';
import {
    AccessVisual,
    AttachedVisual,
    BucketMoment,
    BuiltInVisual,
    CopyVisual,
    GrowVisual,
    MoveMoment,
    NetworkVisual,
    ProviderVisual,
    StorageCard,
    StorageStage,
    UploadCode,
} from '@/components/marketing/storage-visuals';
import { featureMetadata } from '@/lib/feature-metadata';

export const metadata = featureMetadata(
    '/features/storage',
    'launchroom Buckets: S3-compatible storage',
    'Store uploads in launchroom Buckets on your own server, with the S3-compatible library you already use. Attach disks and a NAS for databases and files.',
);

const faq: FeatureFaq[] = [
    {
        q: 'Which libraries work with launchroom Buckets?',
        a: 'The AWS SDKs, the s3 disk in Laravel and other S3-compatible clients. Versioning and lifecycle rules aren’t supported.',
        more: { href: '/docs/databases/buckets', text: 'Buckets' },
    },
    {
        q: 'Are uploads part of the backups?',
        a: 'Yes. Files in a Bucket are stored on a normal volume, and scheduled backups include them.',
        more: { href: '/docs/databases/backups', text: 'Backups' },
    },
    {
        q: 'Can I keep the files at a provider instead?',
        a: 'Yes, at Cloudflare R2, Amazon S3 or Backblaze B2. You choose for each environment, for example R2 for production and your own server for staging. Your code stays the same.',
    },
    {
        q: 'What happens when a disk is full?',
        a: 'You get an alert before that. Then you move the app or database to a larger disk in the dashboard. It keeps running while the data is copied and stops for the last changes.',
        more: { href: '/docs/servers/storage', text: 'Storage' },
    },
];

const requirements = [
    {
        title: 'Buckets',
        text: 'A Bucket runs on one of your servers, with an optional copy on a second one. Versioning and lifecycle rules aren’t supported.',
        href: '/docs/databases/buckets',
        link: 'Bucket docs',
    },
    {
        title: 'Attached disks',
        text: 'You need a Linux server with Docker 26 or newer. The docs have steps for creating a block storage volume at common cloud providers.',
        href: '/docs/servers/storage#add-a-disk',
        link: 'Add a disk',
    },
    {
        title: 'Network storage',
        text: 'The storage has to support NFS 4.1 or 4.2, and the server needs Docker 26 too. For SMB, mount the share on the server first. Keep databases on a built-in or attached disk.',
        href: '/docs/servers/storage#add-network-storage',
        link: 'Add network storage',
    },
];

export default function Page() {
    return (
        <>
            <FeatureHero
                label="Storage"
                title="Your apps’ data, on your own disks."
                lead="Uploads go into a launchroom Bucket. Databases and files go on the disk you choose: the one built in, one you attach, or a NAS."
                docsHref="/docs/servers/storage"
                visual={<StorageStage />}
                framed={false}
            />

            <Section tone="frame" labelledBy="buckets-title">
                <SectionHeading
                    id="buckets-title"
                    label="Buckets"
                    title="launchroom Buckets for your uploads."
                    align="center"
                >
                    Add a Bucket to the canvas and connect it to your app. launchroom creates the keys and passes them
                    to your app.
                </SectionHeading>
                <BucketMoment className="mt-12" />

                <div className="mt-16 grid items-center gap-8 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:gap-16">
                    <div className="flex flex-col gap-4">
                        <h3 className="type-title text-balance">S3-compatible</h3>
                        <p className="type-lead text-pretty text-muted-foreground">
                            Use the AWS SDKs, Laravel’s s3 disk or another S3-compatible client. Each upload is stored
                            as a normal file on your disk, and scheduled backups include it.
                        </p>
                        <MoreLink href="/docs/databases/buckets#connecting-an-app">Connect an app</MoreLink>
                    </div>
                    <UploadCode />
                </div>

                <div className="mt-16 grid gap-4 lg:grid-cols-12">
                    <StorageCard
                        title="Private, or public on your domain"
                        visual={<AccessVisual />}
                        className="lg:col-span-7"
                    >
                        Files are private until you make a bucket public. Then anyone can open them at your own domain,
                        for example the pictures in a shop.
                    </StorageCard>
                    <StorageCard title="Room for more files" visual={<GrowVisual />} className="lg:col-span-5">
                        A Bucket can use all the space on its disk. When that runs out, move it to a larger one. Your
                        apps keep the same keys and address.
                    </StorageCard>
                    <StorageCard title="A copy on a second server" visual={<CopyVisual />} className="lg:col-span-5">
                        New files are copied every minute. If the first server goes down, switch to the copy and your
                        apps can use their files again.
                    </StorageCard>
                    <StorageCard
                        title="Or keep the files at a provider"
                        visual={<ProviderVisual />}
                        className="lg:col-span-7"
                    >
                        Use Cloudflare R2, Amazon S3 or Backblaze B2 for production and your own server for staging. You
                        choose per environment, and your code stays the same.
                    </StorageCard>
                </div>
            </Section>

            <Section labelledBy="disks-title">
                <SectionHeading
                    id="disks-title"
                    label="Disks and network storage"
                    title="Choose the disk for each service."
                    align="center"
                >
                    Put a busy database on a fast disk and large files on the NAS. The Storage page shows every disk,
                    what is on it and how much space is left.
                </SectionHeading>
                <div className="mt-12 grid gap-4 lg:grid-cols-3">
                    <StorageCard title="Built-in disks" visual={<BuiltInVisual />}>
                        Every server you add brings its own disk. New services use it unless you pick another one.
                    </StorageCard>
                    <StorageCard title="Attached disks" visual={<AttachedVisual />}>
                        A block storage volume from your cloud provider, a second drive or a USB disk. launchroom sets
                        it up and connects it again after every restart.
                    </StorageCard>
                    <StorageCard title="Network storage" visual={<NetworkVisual />}>
                        A NAS at home or a file service in the cloud. Several servers can use it at the same time.
                    </StorageCard>
                </div>
                {/* The dashboard's own card at its real size; phones get its phone layout. */}
                <div className="mx-auto mt-16 max-w-[1110px] overflow-hidden rounded-[14px] shadow-float sm:mt-20">
                    <Screenshot
                        id="storage-topology"
                        caption={false}
                        sizes="(min-width: 1158px) 1110px, 100vw"
                        frameless
                        className="max-sm:hidden"
                    />
                    <Screenshot
                        id="storage-topology-mobile"
                        caption={false}
                        sizes="100vw"
                        frameless
                        className="sm:hidden"
                    />
                </div>
            </Section>

            <Section tone="frame" labelledBy="move-title">
                <SectionHeading id="move-title" label="Moving" title="Move a service to a larger disk." align="center">
                    The service keeps running while its data is copied. It then stops for the last changes, from a few
                    seconds to several minutes, depending on how much it writes. You see an estimate before you start.
                </SectionHeading>
                <MoveMoment className="mt-12" />
                <p className="mt-8 text-center text-[15px] text-pretty text-muted-foreground">
                    The same works for databases, Buckets and apps with volumes. You can also take a whole disk to
                    another server.{' '}
                    <MoreLink href="/docs/servers/storage#move-a-service-to-another-storage">How moving works</MoreLink>
                </p>
            </Section>

            <Section labelledBy="need-title">
                <SectionHeading id="need-title" title="What you need" />
                <div className="mt-10 grid gap-x-10 gap-y-8 md:grid-cols-3">
                    {requirements.map((r) => (
                        <div key={r.title} className="flex flex-col gap-2 border-t border-border pt-5">
                            <h3 className="type-heading">{r.title}</h3>
                            <p className="flex-1 text-[15px] leading-6 text-pretty text-muted-foreground">{r.text}</p>
                            <span className="mt-2">
                                <MoreLink href={r.href}>{r.link}</MoreLink>
                            </span>
                        </div>
                    ))}
                </div>
            </Section>
            <FeatureFooter current="/features/storage" faq={faq} />
        </>
    );
}
