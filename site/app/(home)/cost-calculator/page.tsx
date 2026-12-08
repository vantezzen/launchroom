import type { Metadata } from 'next';
import { CostCalculator } from '@/components/marketing/cost-calculator';
import { ClosingInstall } from '@/components/marketing/seo-page';
import { Container, Section } from '@/components/marketing/section';
import { launchroomOverheadGb, minimumServerGb } from '@/lib/pricing';

export const metadata: Metadata = {
    title: 'Hosting cost calculator: a platform bill on one server',
    description:
        'Compare what your apps, workers and databases cost on Heroku, Render, Railway, Fly.io and Laravel Cloud with one VPS running launchroom.',
    alternates: { canonical: '/cost-calculator' },
};

const assumptions = [
    'Every service runs all month. Platforms that scale to zero cost less for apps that sleep.',
    'Bandwidth, storage, build minutes and paid support are left out on every side.',
    'Railway counts memory only, so its real bill is higher by the CPU your apps use.',
    `The server needs the memory of your services, plus ${launchroomOverheadGb} GB for launchroom and builds, and at least ${minimumServerGb} GB.`,
    'Databases count 512 MB and Redis 256 MB on the server.',
    'A hosting platform includes work you do yourself on a server: updates of the operating system, and a plan for when the server fails.',
];

export default function Page() {
    return (
        <>
            <section aria-labelledby="calc-title" className="pt-16 pb-4 sm:pt-24">
                <Container>
                    <div className="flex max-w-[760px] flex-col gap-5">
                        <p className="type-label text-muted-foreground">Cost calculator</p>
                        <h1 id="calc-title" className="type-hero text-[clamp(2.25rem,5.5vw,3.75rem)] text-balance">
                            Your platform bill on one server.
                        </h1>
                        <p className="max-w-[640px] text-lg leading-8 text-pretty text-muted-foreground">
                            Enter what you run. The calculator prices it on hosting platforms and on one VPS with
                            launchroom, which deploys from git, runs the databases and backs them up.
                        </p>
                    </div>
                </Container>
            </section>
            <Section labelledBy="calc-title" className="pt-8 sm:pt-10">
                <CostCalculator />
            </Section>
            <Section tone="frame" labelledBy="assumptions-title">
                <div className="mx-auto max-w-[760px]">
                    <h2 id="assumptions-title" className="type-section">
                        How the numbers are made
                    </h2>
                    <ul className="mt-6 flex list-disc flex-col gap-2 pl-5 text-muted-foreground">
                        {assumptions.map((a) => (
                            <li key={a}>{a}</li>
                        ))}
                    </ul>
                </div>
            </Section>
            <ClosingInstall placement="calculator" />
        </>
    );
}
