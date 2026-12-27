import { PlatformStage } from '@/components/marketing/platform-stage';
import { Screenshot } from '@/components/screenshot';
import { ArchitectureDiagram } from '@/components/marketing/architecture';
import { FactGrid, FeatureFooter, FeatureHero, type FeatureFaq } from '@/components/marketing/feature-page';
import { FeatureRow, Section, SectionHeading } from '@/components/marketing/section';
import { JoinMoment } from '@/components/marketing/moments';
import { ServerView } from '@/components/marketing/showcase';
import { featureMetadata } from '@/lib/feature-metadata';

export const metadata = featureMetadata(
    '/features/servers',
    'Multi-server hosting without Kubernetes',
    'Start on one VPS and add servers with one command each. launchroom sets up the private network, the image registry and the routing between them.',
);

const faq: FeatureFaq[] = [
    {
        q: 'What happens when a server fails?',
        a: 'About 90 seconds after the last contact, launchroom starts its apps without a volume on your other servers. Databases and apps with files belong to one server. You restore them on another one from their latest backup.',
        more: { href: '/docs/servers/replace-a-server', text: 'Replace a server' },
    },
    {
        q: 'Do I need Kubernetes or Docker Swarm?',
        a: 'No. launchroom runs containers with Docker on each server and does the planning itself: which server builds, where an app runs and how requests get there. You don’t write any cluster configuration.',
        more: { href: '/docs/how-it-works/architecture', text: 'Architecture' },
    },
    {
        q: 'Can I install it on a server that already runs nginx or Docker Compose?',
        a: 'Your containers and files stay as they are. launchroom needs ports 80 and 443, so nginx or another web server can’t use them at the same time. It can import your Compose apps. To try it without touching a running server, use a spare one.',
        more: { href: '/docs/migrate/from-another-platform', text: 'Move existing apps' },
    },
    {
        q: 'Is one server enough?',
        a: 'Yes. One VPS runs the dashboard, the builds, your apps and their databases. Add a server when you want builds elsewhere, more capacity or a second way in for visitors.',
    },
    {
        q: 'Which machines can join?',
        a: 'Linux machines with an x86_64 or arm64 processor, such as a VPS, a mini PC or an old desktop. Macs with OrbStack, Docker Desktop or Colima can join too.',
        more: { href: '/docs/servers/add-a-server', text: 'Requirements' },
    },
    {
        q: 'Do I have to open ports or exchange SSH keys?',
        a: 'No. A new server connects out to your launchroom, and launchroom sets up the encrypted private network. Only servers that receive visitors need ports 80 and 443.',
        more: { href: '/docs/how-it-works/mesh', text: 'Private network' },
    },
    {
        q: 'Do my apps stay online when the dashboard is down?',
        a: 'Yes. Each server keeps its last instructions and continues to run and serve your apps. You can’t deploy or change settings until the dashboard is back.',
        more: { href: '/docs/operations/when-the-dashboard-is-down', text: 'When the dashboard is down' },
    },
];

export default function Page() {
    return (
        <>
            <FeatureHero
                label="Servers"
                title="One VPS is enough. More join with one line."
                lead="launchroom runs the dashboard, builds, apps and databases on a single server. When you want more, run one command on the next machine and it joins."
                docsHref="/docs/servers/add-a-server"
                framed={false}
                visual={<ServerView />}
            />
            <Section tone="frame" labelledBy="join-title">
                <SectionHeading id="join-title" label="Add a server" title="One command, and it's in." align="center">
                    Run the line from Add server on the new machine. It connects out to your launchroom, joins the
                    private network and starts on the work you give it. Behind a home router it works the same: no
                    ports, no tunnel, no static IP.
                </SectionHeading>
                <JoinMoment className="mx-auto mt-12 max-w-[980px]" />
            </Section>
            <Section labelledBy="view-title">
                <SectionHeading id="view-title" label="Overview" title="Every server, on one screen.">
                    See each server with its location, its load over time and how the servers connect. Each server page
                    lists what runs there, with CPU and memory per service.
                </SectionHeading>
                <div className="mt-12">
                    <Screenshot id="server-topology" caption={false} sizes="(min-width: 1200px) 1180px, 100vw" />
                </div>
            </Section>
            <Section tone="frame" labelledBy="mesh-title">
                <FeatureRow
                    wide
                    id="mesh-title"
                    label="Private network"
                    title="The database can live on another server."
                    visual={<PlatformStage />}
                    points={[
                        'Apps reach a database by the same name, wherever it runs',
                        'Ports open on the private network only, and only for the servers that use them',
                        'Latency and bandwidth are measured between every pair of servers',
                    ]}
                    more={{ href: '/docs/how-it-works/mesh', text: 'How the private network works' }}
                >
                    Put the database on the server with the big disk and the app on the one close to your users. The
                    connection keeps working without any change to the app.
                </FeatureRow>
            </Section>
            <Section labelledBy="arch-heading">
                <SectionHeading
                    id="arch-heading"
                    label="Server topology"
                    title="Start with one. Grow when you need to."
                />
                <div className="mt-10 max-w-[960px] rounded-sheet border border-border bg-frame p-4 sm:p-6">
                    <ArchitectureDiagram />
                </div>
            </Section>
            <Section tone="frame" labelledBy="facts-title">
                <h2 id="facts-title" className="sr-only">
                    Details
                </h2>
                <FactGrid
                    facts={[
                        { title: 'Roles', text: 'Each server builds, runs apps, serves traffic, or any mix of these.' },
                        {
                            title: 'Replicas',
                            text: 'Set the number of replicas; launchroom places them on your servers.',
                        },
                        { title: 'Self-healing', text: 'Replicas move when a server stops reporting for 90 seconds.' },
                        { title: 'More edges', text: 'Let a second server serve traffic. Certificates are shared.' },
                        {
                            title: 'Replace a server',
                            text: 'Move a dead server’s roles to a new one and restore its databases.',
                        },
                        {
                            title: 'Apps keep serving',
                            text: 'Servers keep their last instructions while the dashboard is offline.',
                        },
                    ]}
                />
            </Section>
            <FeatureFooter current="/features/servers" faq={faq} />
        </>
    );
}
