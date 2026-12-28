import Link from 'next/link';
import { ArrowRight, Database, Network, ShieldCheck } from 'lucide-react';
import { Screenshot } from '@/components/screenshot';
import { ButtonLink } from '@/components/marketing/button';
import { CopyCommand } from '@/components/marketing/copy-command';
import { DemoVideo } from '@/components/marketing/demo-video';
import { GitHubMark } from '@/components/marketing/github-mark';
import { CanvasStage } from '@/components/marketing/canvas-stage';
import { ImportPicture, OneFolderPicture, PictureCard, SmallServerPicture } from '@/components/marketing/reasons';
import {
    Chapter,
    HostChoice,
    ManagedStage,
    ProductionCard,
    PushStage,
    RecoveryStage,
    RollbackStage,
} from '@/components/marketing/story';
import { regions, ShotFrame } from '@/components/marketing/insights';
import { Container, MoreLink, Section, SectionHeading } from '@/components/marketing/section';
import { ScalingStage } from '@/components/marketing/scaling';
import { SecurityMoment, SecurityUpdate } from '@/components/marketing/security-model';
import { JsonLd } from '@/components/marketing/seo-page';
import { whatIsLaunchroom } from '@/lib/seo/faq';
import { PullRequestPreview } from '@/components/marketing/showcase';
import { OverviewButton, VideoDialog } from '@/components/marketing/walkthrough';
import { YouTubeVideo } from '@/components/youtube-video';
import { eventAttributes } from '@/lib/analytics';
import { githubUrl, installCommand, licenseUrl, siteUrl, tutorialVideo } from '@/lib/shared';

const builds = [
    'Next.js',
    'Laravel',
    'Django',
    'Rails',
    'FastAPI',
    'Node.js',
    'PHP',
    'WordPress',
    'Static sites',
    'Dockerfile',
    'Docker image',
    'Compose file',
];

const differences = [
    { icon: ShieldCheck, title: 'Web firewall included', text: 'It checks every request from the first deploy.' },
    {
        icon: Database,
        title: 'A database for each preview',
        text: 'With previews on, each pull request gets a new one or a copy from a backup.',
    },
    {
        icon: Network,
        title: 'Several servers, set up for you',
        text: 'launchroom adds the private network, the image registry and the routing.',
    },
];

const faq: { q: string; a: string; more?: { href: string; text: string } }[] = [
    {
        q: 'Is launchroom free?',
        a: 'Yes. launchroom is open source under the MIT license. There is no paid edition, no account with us and no usage limit. You pay your server provider, nothing else.',
    },
    {
        q: 'Do I need to know how to run a server?',
        a: 'You need to rent one and open a terminal on it once, to paste the install command. The guide shows both. After that you work in the dashboard in your browser.',
        more: { href: '/docs/getting-started/get-a-server', text: 'Get a server' },
    },
    {
        q: 'What do I still take care of?',
        a: 'You rent the server, point your domain at it and connect S3-compatible storage for the backups. You get an alert when something needs you, for example when a disk fills up. A server can’t report its own outage, so with one server you also add a free uptime monitor from outside. The installer can turn on automatic security updates for the operating system, and new launchroom versions install from the dashboard or automatically at night.',
        more: { href: '/docs/observability/alerts#when-the-whole-server-is-down', text: 'Monitor a single server' },
    },
    {
        q: 'Can I keep teams or clients apart?',
        a: 'Yes. One launchroom can hold several teams, each with its own projects, members, settings and servers. A server belongs to one team. Members get one of four roles, from owner to viewer.',
        more: { href: '/docs/teams-and-security/teams-and-roles', text: 'Teams and roles' },
    },
    {
        q: 'Do I need more than one server?',
        a: 'No. One VPS runs the dashboard, the builds, your apps and their databases. Add a second machine when you want builds elsewhere or more capacity.',
    },
    {
        q: 'How do visitors reach an app on my computer at home?',
        a: 'They connect to your VPS. It has the public address and the certificate, and passes each request to your computer over the private network. Your router needs no open ports and no static IP. If the computer only builds, visitors never connect to it at all.',
    },
    {
        q: 'How does it compare to other platforms?',
        a: 'launchroom is managed: backups with weekly restore tests, a web firewall, analytics and previews with their own database are part of it, and a new server gets its private network, image registry and routing when it joins. The comparison pages list the differences for each platform, including where the other one is the better choice.',
        more: { href: '/alternatives', text: 'Comparisons' },
    },
    {
        q: 'Do I need to know Docker?',
        a: 'No. launchroom detects Next.js, Laravel, Django, FastAPI, Node servers, static sites and more, and builds them without a Dockerfile. If your repository has one, launchroom uses it.',
    },
    {
        q: 'What does the installer change on my server?',
        a: 'It creates one folder and starts containers. If the server needs it, the installer asks before it installs Docker, adds a swap file, raises a file watcher limit, loads a security profile for builds or turns on automatic security updates and fail2ban. Your other containers and files stay as they are.',
        more: { href: '/docs/getting-started/install#what-the-installer-may-ask', text: 'Every change, listed' },
    },
    {
        q: 'What happens when a server fails?',
        a: 'With several servers, launchroom moves your apps to a healthy one about 90 seconds after a server stops reporting. Databases stay with their disk: you pick a replacement server and launchroom restores them from the latest backup. With one server, you restore everything on a new one with your recovery kit.',
        more: { href: '/docs/servers/replace-a-server', text: 'Replace a server' },
    },
    {
        q: 'What runs underneath?',
        a: 'Docker runs your apps, Caddy serves HTTPS and WireGuard connects your servers. launchroom sets up all three.',
    },
    {
        q: 'What happens to my apps if the dashboard goes down?',
        a: 'They keep running. Each server keeps the last instructions it received. You can restore the dashboard on any machine with one command and your recovery kit.',
    },
    {
        q: 'Is it secure?',
        a: 'Every public service sits behind a web firewall with the OWASP Core Rule Set, and launchroom checks the packages of every running image against public vulnerability data. The dashboard never logs into your servers. Each server fetches signed instructions and checks them against its own rules. Secrets are encrypted, and every project environment has its own network.',
    },
];

export default function HomePage() {
    return (
        <>
            <JsonLd
                data={{
                    '@context': 'https://schema.org',
                    '@graph': [
                        {
                            '@type': 'SoftwareApplication',
                            name: 'launchroom',
                            url: siteUrl,
                            description: whatIsLaunchroom,
                            applicationCategory: 'DeveloperApplication',
                            operatingSystem: 'Linux',
                            license: licenseUrl,
                            sameAs: githubUrl,
                            offers: { '@type': 'Offer', price: '0', priceCurrency: 'USD' },
                        },
                        {
                            '@type': 'FAQPage',
                            mainEntity: faq.map((f) => ({
                                '@type': 'Question',
                                name: f.q,
                                acceptedAnswer: { '@type': 'Answer', text: f.a },
                            })),
                        },
                    ],
                }}
            />
            <section aria-labelledby="hero-title" className="pt-12 pb-16 sm:pt-16 sm:pb-24">
                <Container className="flex flex-col items-center text-center">
                    <a
                        href={licenseUrl}
                        className="mb-6 inline-flex items-center gap-2 rounded-full border border-border bg-card px-3 py-1 text-[13px] text-muted-foreground shadow-card transition-colors duration-150 hover:border-border-strong hover:text-foreground"
                    >
                        Self-hosted, free and open source
                        <ArrowRight className="size-3.5" aria-hidden="true" />
                    </a>
                    <h1 id="hero-title" className="type-hero text-balance text-foreground">
                        The comfort of a cloud host.{' '}
                        <span className="lr-highlight sm:mx-auto sm:block sm:w-fit">On your server.</span>
                    </h1>
                    <p className="mt-5 max-w-[640px] text-[17px] leading-7 text-pretty text-muted-foreground sm:text-lg">
                        launchroom handles the pain points of self-hosting, so you can concentrate on your product.
                        HTTPS, a web firewall and automatic rollback are set up for you. Daily backups start once you
                        connect storage, and pull requests can get their own preview.
                    </p>
                    <CopyCommand command={installCommand} placement="hero" className="mt-8 w-full max-w-[600px]" />
                    <p className="mt-3 text-[13px] text-muted-foreground">
                        Runs on a Linux server.{' '}
                        <Link
                            href="/docs/getting-started/get-a-server"
                            {...eventAttributes('cta-click', { target: 'get-a-server', placement: 'hero' })}
                            className="text-foreground underline decoration-border-strong underline-offset-4 transition-colors duration-150 hover:decoration-foreground"
                        >
                            Get one for about €6 a month
                        </Link>
                    </p>
                    <div className="mt-4 flex flex-wrap items-center justify-center gap-3">
                        <ButtonLink
                            href="/docs/getting-started/install"
                            {...eventAttributes('cta-click', { target: 'install-guide', placement: 'hero' })}
                        >
                            Install guide
                        </ButtonLink>
                        <ButtonLink
                            href={githubUrl}
                            variant="secondary"
                            {...eventAttributes('github-click', { placement: 'hero' })}
                        >
                            <GitHubMark className="size-4" />
                            Star on GitHub
                        </ButtonLink>
                    </div>
                    <OverviewButton className="mt-6" />
                </Container>

                <Container className="mt-12 sm:mt-14">
                    <div className="rounded-[20px] border border-border bg-background p-1.5 shadow-float sm:p-2">
                        <Screenshot
                            id="canvas"
                            caption={false}
                            sizes="(min-width: 1200px) 1180px, 230vw"
                            className="[&>div]:aspect-[16/10] [&>div]:rounded-[14px] sm:[&>div]:aspect-auto [&_img]:-mt-[39%] [&_img]:-ml-[110%] [&_img]:w-[227%] [&_img]:max-w-none sm:[&_img]:m-0 sm:[&_img]:w-full"
                        />
                    </div>
                    <p className="mt-8 flex flex-wrap items-center justify-center gap-x-3 gap-y-2 text-center text-[15px] text-muted-foreground">
                        Our own launchroom handled 234 million requests in 30 days on one €12 server.
                        <MoreLink href="/case-study">See the setup</MoreLink>
                    </p>
                </Container>
            </section>

            <section
                aria-labelledby="managed-title"
                className="border-t border-border bg-frame pt-20 sm:pt-28 pb-20 sm:pb-24"
            >
                <Container>
                    <SectionHeading id="managed-title" title="Managed, on your own server." align="center">
                        This is acme-store, a small online shop. launchroom takes care of everything around its code.
                    </SectionHeading>
                    <ManagedStage className="mx-auto mt-12 max-w-[1080px]" />
                    <div className="mx-auto mt-14 max-w-[1080px]">
                        <h3 className="text-center text-[20px] font-semibold tracking-[-0.02em]">
                            What’s different from Coolify
                        </h3>
                        <ul className="mt-6 grid gap-x-10 gap-y-6 md:grid-cols-3">
                            {differences.map(({ icon: Icon, title, text }) => (
                                <li key={title} className="flex gap-3.5">
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-[12px] border border-border bg-card shadow-card">
                                        <Icon className="size-[18px]" aria-hidden="true" />
                                    </span>
                                    <span className="flex flex-col gap-1">
                                        <span className="text-[15px] leading-5 font-semibold">{title}</span>
                                        <span className="text-[14px] leading-[22px] text-muted-foreground">{text}</span>
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <div className="mt-8 flex justify-center">
                            <MoreLink href="/alternatives/coolify">Full comparison</MoreLink>
                        </div>
                    </div>
                </Container>
            </section>

            <Chapter
                id="canvas-title"
                when="Day one"
                title="Your whole project on one canvas."
                text="The canvas shows your apps and databases and how they connect. Import a project from Heroku or start with an empty one."
                after={
                    <>
                        <MoreLink href="/migrate">Import from eleven platforms</MoreLink>
                        <MoreLink href="/features/databases">Databases</MoreLink>
                    </>
                }
            >
                <CanvasStage className="mx-auto max-w-[1040px]" />
            </Chapter>

            <Chapter
                id="push-title"
                when="The first push"
                title="Push your code. It’s online."
                text="launchroom recognizes the framework, builds the new version and checks that it works before visitors see it."
                tone="frame"
                after={<MoreLink href="/features/deployments">Deployments</MoreLink>}
            >
                <PushStage className="mx-auto max-w-[1040px]" />
                <ul className="mx-auto mt-8 flex max-w-[820px] flex-wrap justify-center gap-2">
                    {builds.map((b) => (
                        <li
                            key={b}
                            className="rounded-full border border-border bg-card px-3 py-1 text-[14px] text-foreground"
                        >
                            {b}
                        </li>
                    ))}
                </ul>
            </Chapter>

            <Chapter
                id="preview-title"
                when="The first pull request"
                title="Try the change before customers do."
                text="The next change adds saved cards to the checkout. With previews switched on, launchroom deploys the pull request to its own address, with its own database, and posts the link."
                after={<MoreLink href="/docs/projects/previews">Previews</MoreLink>}
            >
                <div className="mx-auto max-w-[620px]">
                    <PullRequestPreview />
                </div>
            </Chapter>

            <Chapter
                id="servers-title"
                when="The shop grows"
                title="Add servers as you need them."
                text="Each new server joins with one command over a private network and takes one job: builds, apps or traffic. The shop and its address stay the same."
                tone="frame"
                after={<MoreLink href="/features/servers">Servers</MoreLink>}
            >
                <ScalingStage className="mx-auto max-w-[1120px]" />
            </Chapter>

            <Chapter
                id="rollback-title"
                when="A bad release"
                title="Automatic rollback for failed deploys."
                text="The gift card release crashes. launchroom goes back to the version before it and tells the team what broke, so the shop stays open."
                after={<MoreLink href="/docs/projects/rollback">Rollback</MoreLink>}
            >
                <RollbackStage className="mx-auto max-w-[1040px]" />
            </Chapter>

            <Chapter
                id="security-title"
                when="The first attack"
                title="A web firewall in front of your app."
                text="Bots find every public address. launchroom blocks common attacks before they reach the shop, counts the traffic and reports packages that need a security update."
                tone="frame"
                after={
                    <>
                        <MoreLink href="/features/security">Security</MoreLink>
                        <MoreLink href="/features/analytics">Analytics</MoreLink>
                    </>
                }
            >
                <SecurityMoment className="mx-auto max-w-[1120px]" />
                <SecurityUpdate className="mx-auto mt-5 max-w-[1120px]" />
                <ShotFrame
                    id="analytics-service"
                    region={regions.analyticsTop}
                    phoneRegion={regions.analyticsPhone}
                    className="mx-auto mt-5 max-w-[1120px]"
                />
            </Chapter>

            <Chapter
                id="recovery-title"
                when="The server breaks"
                title="Automatic backups and full recovery."
                text="A disk fails overnight. You choose a new server, and launchroom puts the apps, databases and files back on it from the latest backup. If launchroom ran on the failed server too, the installer restores it first."
                after={<MoreLink href="/features/databases">Backups and recovery</MoreLink>}
            >
                <RecoveryStage className="mx-auto max-w-[1040px]" />
            </Chapter>

            <section aria-labelledby="own-title" className="pt-4 pb-20 sm:pb-28">
                <Container>
                    <ProductionCard />
                </Container>
            </section>

            <Section tone="frame" labelledBy="host-title">
                <SectionHeading id="host-title" title="Runs on any Linux server." align="center">
                    launchroom is open source, so there is no account to create and nothing to pay us.
                </SectionHeading>
                <HostChoice className="mx-auto mt-10 max-w-[900px]" />
                <div className="mt-8 flex flex-wrap justify-center gap-x-6 gap-y-3">
                    <MoreLink href="/docs/getting-started/get-a-server">Servers that fit</MoreLink>
                    <MoreLink href="/docs/servers/run-at-home">Run it at home</MoreLink>
                    <MoreLink href="/alternatives">Compare platforms</MoreLink>
                </div>
            </Section>

            <Section labelledBy="start-title">
                <SectionHeading id="start-title" title="Start with one command." align="center">
                    Run it on the server and open the dashboard in your browser. The installer sets up the rest.
                </SectionHeading>
                <ul className="mt-12 grid gap-5 lg:grid-cols-3">
                    <PictureCard
                        title="A small server is enough"
                        picture={<SmallServerPicture />}
                        more={{ href: '/docs/getting-started/get-a-server', text: 'Servers you can pick' }}
                    >
                        2 vCPU and 4 GB of memory run the dashboard, the builds and your first apps.
                    </PictureCard>
                    <PictureCard
                        title="Bring your projects along"
                        picture={<ImportPicture />}
                        more={{ href: '/migrate', text: 'All eleven platforms' }}
                    >
                        Import from Coolify, Vercel, Heroku, Railway and others, including the data in your databases.
                        The old platform keeps serving until you switch.
                    </PictureCard>
                    <PictureCard
                        title="It stays in one folder"
                        picture={<OneFolderPicture />}
                        more={{ href: '/docs/getting-started/install#uninstall', text: 'Install and uninstall' }}
                    >
                        launchroom runs in Docker and uses ports 80 and 443. The installer asks before it changes
                        anything outside its folder, and one command removes launchroom again.
                    </PictureCard>
                </ul>
            </Section>

            <DemoVideo />

            <Section id="walkthrough" labelledBy="walkthrough-title">
                <SectionHeading
                    id="walkthrough-title"
                    label="Walkthrough"
                    title="See all of it before you install."
                    align="center"
                >
                    In 20 minutes, from the install command to a running app and through every part of the dashboard.
                </SectionHeading>
                <YouTubeVideo {...tutorialVideo} className="mx-auto mt-12 max-w-[1080px]" />
                <div className="mt-8 flex flex-wrap justify-center gap-x-6 gap-y-3">
                    <MoreLink href={githubUrl}>Read the code</MoreLink>
                    <MoreLink href={`${githubUrl}/actions/workflows/ci.yml`}>See the tests run</MoreLink>
                    <MoreLink href={`${githubUrl}#verify-the-release`}>Verify a release</MoreLink>
                    <MoreLink href="/changelog">Changelog</MoreLink>
                </div>
            </Section>

            <Section labelledBy="faq-title">
                <div className="grid gap-12 lg:grid-cols-[minmax(0,4fr)_minmax(0,8fr)]">
                    <SectionHeading id="faq-title" label="FAQ" title="Questions and answers." />
                    <div className="flex flex-col">
                        {faq.map((f) => (
                            <details key={f.q} className="group border-b border-border py-5 first:pt-0">
                                <summary className="flex cursor-pointer list-none items-center justify-between gap-6 text-[16px] font-medium [&::-webkit-details-marker]:hidden">
                                    {f.q}
                                    <span
                                        aria-hidden="true"
                                        className="text-xl leading-none text-muted-foreground transition-transform duration-150 group-open:rotate-45"
                                    >
                                        +
                                    </span>
                                </summary>
                                <p className="mt-3 max-w-[65ch] text-[15px] leading-7 text-muted-foreground">{f.a}</p>
                                {f.more ? (
                                    <div className="mt-3">
                                        <MoreLink href={f.more.href}>{f.more.text}</MoreLink>
                                    </div>
                                ) : null}
                            </details>
                        ))}
                    </div>
                </div>
            </Section>

            <section aria-labelledby="cta-title" className="py-24 sm:py-32">
                <Container className="flex flex-col items-center text-center">
                    <h2 id="cta-title" className="type-section max-w-[22ch] text-balance">
                        Put your first app online.
                    </h2>
                    <p className="mt-4 text-muted-foreground">Free and open source.</p>
                    <CopyCommand command={installCommand} placement="closing" className="mt-10 w-full max-w-[600px]" />
                    <div className="mt-6 flex flex-wrap justify-center gap-3">
                        <ButtonLink
                            href="/docs/getting-started/install"
                            variant="secondary"
                            {...eventAttributes('cta-click', { target: 'install-guide', placement: 'closing' })}
                        >
                            Install guide
                        </ButtonLink>
                        <ButtonLink
                            href="/docs/getting-started/get-a-server"
                            variant="ghost"
                            {...eventAttributes('cta-click', { target: 'get-a-server', placement: 'closing' })}
                        >
                            Get a server first
                        </ButtonLink>
                        <ButtonLink
                            href={githubUrl}
                            variant="ghost"
                            {...eventAttributes('github-click', { placement: 'closing' })}
                        >
                            <GitHubMark className="size-4" />
                            GitHub
                        </ButtonLink>
                    </div>
                </Container>
            </section>
            <VideoDialog />
        </>
    );
}
