import { PatchStage } from '@/components/marketing/feature-visuals';
import { ActionRules, ShotFrame } from '@/components/marketing/insights';
import { SecurityMoment } from '@/components/marketing/security-model';
import { SignedStateCard } from '@/components/marketing/visuals';
import { FactGrid, FeatureFooter, FeatureHero, type FeatureFaq } from '@/components/marketing/feature-page';
import { FeatureRow, Section } from '@/components/marketing/section';
import { Screenshot } from '@/components/screenshot';
import { featureMetadata } from '@/lib/feature-metadata';

export const metadata = featureMetadata(
    '/features/security',
    'Web firewall and automatic security updates',
    'A web firewall in front of every app on your server, vulnerability checks after every build and automatic updates for packages with known flaws.',
);

const faq: FeatureFaq[] = [
    {
        q: 'Can an automatic update break my app?',
        a: 'launchroom only installs fixes within the same major version and checks the new version before visitors see it. If it keeps crashing, the previous version comes back. Your next push gets the fix as well, even if your repository still asks for the old version. You can switch the updates off for each app.',
        more: { href: '/docs/security/security-updates', text: 'Security updates' },
    },
    {
        q: 'What if the firewall blocks a real visitor?',
        a: 'Open the blocked request on the Security page and add an exception for it. You can also set an app to log only, which shows what would be blocked without blocking it.',
        more: { href: '/docs/security/firewall-exceptions', text: 'Exceptions' },
    },
    {
        q: 'Can I install it on a server that already runs nginx or Docker Compose?',
        a: 'Your containers and files stay as they are. launchroom needs ports 80 and 443, so nginx or another web server can’t use them at the same time. It can import your Compose apps. To try it without touching a running server, use a spare one.',
        more: { href: '/docs/migrate/from-another-platform', text: 'Move existing apps' },
    },
    {
        q: 'Does it work with my own Dockerfile?',
        a: 'The firewall and the vulnerability checks do. Automatic updates don’t, because launchroom builds your Dockerfile exactly as you wrote it. You see the fixed version and update it yourself.',
    },
    {
        q: 'Is my app safe with this?',
        a: 'It is better protected against common attacks. A firewall can’t catch everything, and a flaw in your own code still needs a fix from you.',
        more: { href: '/docs/security/web-firewall', text: 'What the firewall checks' },
    },
    {
        q: 'Does launchroom send my data anywhere?',
        a: 'To check for flaws, your launchroom sends package names and versions to the public OSV database, without anything about your projects. You can switch this off.',
        more: { href: '/docs/security/privacy-and-data', text: 'Privacy and data' },
    },
    {
        q: 'What about the server itself?',
        a: 'The installer can turn on automatic security updates and fail2ban for the operating system. The hardening guide covers the rest.',
        more: { href: '/docs/servers/basic-hardening', text: 'Basic hardening' },
    },
];

export default function Page() {
    return (
        <>
            <FeatureHero
                label="Security"
                title="A web firewall for every app you deploy."
                lead="launchroom blocks common attacks, checks your packages for known flaws and installs the fixes. All of it is on from the first deploy."
                docsHref="/docs/security"
                framed={false}
                visual={<SecurityMoment />}
            />
            <Section tone="frame" labelledBy="firewall-title">
                <FeatureRow
                    id="firewall-title"
                    label="Web firewall"
                    title="See what was blocked."
                    wide
                    visual={
                        <ShotFrame
                            id="security-firewall"
                            region={{ x: 24, y: 0, width: 1126, height: 430 }}
                            phoneRegion={{ x: 824, y: 70, width: 326, height: 280 }}
                        />
                    }
                    points={[
                        'Rules from the OWASP Core Rule Set',
                        'Exceptions for requests blocked by mistake',
                        'Log only for each app, to try it first',
                    ]}
                    more={{ href: '/docs/security/web-firewall', text: 'Web firewall' }}
                >
                    The Security page shows every attack type and the apps they aim at.
                </FeatureRow>
            </Section>
            <Section labelledBy="patch-title">
                <FeatureRow
                    id="patch-title"
                    label="Security updates"
                    title="Automatic security updates."
                    wide
                    visual={<PatchStage />}
                    points={[
                        'Fixes within the same major version',
                        'Goes back to the previous version if it keeps crashing',
                        'Can be switched off for each app',
                    ]}
                    more={{ href: '/docs/security/security-updates', text: 'Security updates' }}
                >
                    When a package has a known flaw and a fix, launchroom rebuilds your app with the fixed version and
                    deploys it.
                </FeatureRow>
            </Section>
            <Section tone="frame" labelledBy="checks-title">
                <FeatureRow
                    id="checks-title"
                    label="Vulnerability checks"
                    title="Alerts only when you have to act."
                    visual={<ActionRules />}
                    points={[
                        'Checked after every build and every 6 hours',
                        'Everything else is listed without an alert',
                    ]}
                    more={{ href: '/docs/security/alert-levels', text: 'Alert levels' }}
                >
                    Many known flaws can’t be used against your app. launchroom marks one as urgent only when all of
                    these points are true.
                </FeatureRow>
            </Section>
            <Section labelledBy="investigate-title">
                <FeatureRow
                    id="investigate-title"
                    label="Investigations"
                    title="A look inside after an alert."
                    reverse
                    visual={
                        <Screenshot
                            id="security-finding"
                            caption={false}
                            region={{ x: 462, y: 1140, width: 764, height: 366 }}
                            sizes="(min-width: 1024px) 700px, 100vw"
                        />
                    }
                    points={[
                        'New files and unknown processes',
                        'Attacks that match the flaw',
                        'The next steps to take',
                    ]}
                    more={{ href: '/docs/security/investigations', text: 'Investigations' }}
                >
                    launchroom checks the affected app right away, so the alert already says what it found.
                </FeatureRow>
            </Section>
            <Section tone="frame" labelledBy="signed-title">
                <FeatureRow
                    id="signed-title"
                    label="The platform"
                    title="launchroom never logs into your servers."
                    visual={<SignedStateCard />}
                    points={['No SSH keys to steal from the dashboard', 'Servers only connect out']}
                    more={{ href: '/docs/teams-and-security/security-model', text: 'Security model' }}
                >
                    Your servers fetch signed instructions and refuse anything their own rules don’t allow.
                </FeatureRow>
            </Section>
            <Section labelledBy="facts-title">
                <h2 id="facts-title" className="sr-only">
                    Details
                </h2>
                <FactGrid
                    facts={[
                        { title: 'Package search', text: 'Find every app that runs a certain version of a package.' },
                        { title: 'Bot protection', text: 'A short check page keeps scrapers away from your site.' },
                        {
                            title: 'Encrypted secrets',
                            text: 'Encrypted at rest and never logged or returned by the API.',
                        },
                        { title: 'Audit log', text: 'See who changed what, and check that nobody edited the log.' },
                        {
                            title: 'Two-factor and passkeys',
                            text: 'Four roles for each team, and API tokens that expire.',
                        },
                        { title: 'Signed releases', text: 'The installer checks the signature before anything runs.' },
                    ]}
                />
            </Section>
            <FeatureFooter current="/features/security" faq={faq} />
        </>
    );
}
