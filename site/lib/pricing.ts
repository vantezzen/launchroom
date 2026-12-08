/**
 * Prices for the cost calculator (docs/21 §8). Read from each vendor's own
 * pricing page on `pricesReadOn`, in USD per month without VAT unless the
 * field says EUR. Update the date and the figures together; the page shows
 * the date next to every result.
 */

export const pricesReadOn = '2026-12-08';
export const pricesReadOnLabel = 'December 8, 2026';

export type Size = 0.5 | 1 | 2;

export const sizes: Array<{ value: Size; label: string }> = [
    { value: 0.5, label: '512 MB' },
    { value: 1, label: '1 GB' },
    { value: 2, label: '2 GB' },
];

export type Inputs = {
    apps: number;
    workers: number;
    size: Size;
    postgres: number;
    redis: number;
    members: number;
};

export type Estimate = {
    id: string;
    name: string;
    total: number;
    /** Plan and service names behind the figure. */
    basis: string;
    source: string;
};

const dollars = (n: number) => Math.round(n * 100) / 100;

/** Heroku: the cheapest dyno that has the memory, Essential-1 Postgres, Mini Key-Value Store. */
function heroku(i: Inputs): Estimate {
    const dyno = {
        0.5: { name: 'Basic', price: 7 },
        1: { name: 'Standard-2X', price: 50 },
        2: { name: 'Performance-M', price: 250 },
    }[i.size];
    const total = (i.apps + i.workers) * dyno.price + i.postgres * 9 + i.redis * 3;
    return {
        id: 'heroku',
        name: 'Heroku',
        total: dollars(total),
        basis: `${dyno.name} dynos, Postgres Essential-1, Key-Value Store Mini`,
        source: 'https://www.heroku.com/pricing',
    };
}

/** Render: Hobby workspace for one person, Pro for teams; the smallest instance with the memory. */
function render(i: Inputs): Estimate {
    const instance = {
        0.5: { name: '512 MB', price: 7 },
        1: { name: '2 GB', price: 25 },
        2: { name: '2 GB', price: 25 },
    }[i.size];
    const workspace = i.members > 1 ? 25 : 0;
    const total = workspace + (i.apps + i.workers) * instance.price + i.postgres * 19 + i.redis * 10;
    return {
        id: 'render',
        name: 'Render',
        total: dollars(total),
        basis: `${i.members > 1 ? 'Pro' : 'Hobby'} workspace, ${instance.name} instances, Postgres with 1 GB, Key Value 256 MB`,
        source: 'https://render.com/pricing',
    };
}

/**
 * Railway bills what services use. This counts memory at the size you picked,
 * running all month, and leaves CPU and egress out, so the real bill is higher.
 */
function railway(i: Inputs): Estimate {
    const memoryGb = (i.apps + i.workers) * i.size + i.postgres * 0.5 + i.redis * 0.25;
    const fee = i.members > 1 ? 20 : 5;
    const usage = memoryGb * 10;
    return {
        id: 'railway',
        name: 'Railway',
        total: dollars(Math.max(fee, usage)),
        basis: `${i.members > 1 ? 'Pro' : 'Hobby'} plan, memory only at $10 per GB, CPU and egress not counted`,
        source: 'https://railway.com/pricing',
    };
}

/** Fly.io: always-on shared machines, Managed Postgres Basic, Redis as a 256 MB machine. */
function fly(i: Inputs): Estimate {
    const machine = {
        0.5: { name: 'shared-cpu-1x 512 MB', price: 3.69 },
        1: { name: 'shared-cpu-1x 1 GB', price: 6.7 },
        2: { name: 'shared-cpu-2x 2 GB', price: 13.39 },
    }[i.size];
    const total = (i.apps + i.workers) * machine.price + i.postgres * 38 + i.redis * 2.19;
    return {
        id: 'fly',
        name: 'Fly.io',
        total: dollars(total),
        basis: `${machine.name} machines running all month, Managed Postgres Basic`,
        source: 'https://docs.fly.io/about/pricing',
    };
}

/** Laravel Cloud: Growth plan, compute at its monthly cap, MySQL Flex 2 GB, Valkey Flex 250 MB. */
function laravelCloud(i: Inputs): Estimate {
    const compute = { 0.5: 6, 1: 12, 2: 24 }[i.size];
    const usage = (i.apps + i.workers) * compute + i.postgres * 22 + i.redis * 6;
    const total = 20 + Math.max(0, usage - 5);
    return {
        id: 'laravel-cloud',
        name: 'Laravel Cloud',
        total: dollars(total),
        basis: 'Growth plan, compute at its monthly cap, MySQL Flex 2 GB, Valkey Flex 250 MB',
        source: 'https://laravel.com/cloud/pricing',
    };
}

export function platformEstimates(i: Inputs): Estimate[] {
    return [heroku(i), render(i), railway(i), fly(i), laravelCloud(i)];
}

/** Usage-priced platforms the calculator doesn't estimate. */
export const notEstimated = [
    {
        name: 'Vercel',
        text: 'Pro is $20 per deploying seat with $20 of usage included. Functions, bandwidth and Postgres through Neon add to it by usage.',
        source: 'https://vercel.com/pricing',
    },
    {
        name: 'Netlify',
        text: 'Pro is $20 per team with 3,000 credits. Deploys, bandwidth and compute use credits.',
        source: 'https://www.netlify.com/pricing/',
    },
];

/** Memory launchroom itself and a build need next to your services. */
export const launchroomOverheadGb = 1.5;
/** The docs recommend 4 GB so builds run on the same server. */
export const minimumServerGb = 4;

export function memoryNeeded(i: Inputs): number {
    const services = (i.apps + i.workers) * i.size + i.postgres * 0.5 + i.redis * 0.25;
    return Math.max(minimumServerGb, Math.ceil(services + launchroomOverheadGb));
}

export type ServerPlan = { name: string; ramGb: number; vcpu: number; price: number; currency: 'USD' | 'EUR' };
export type ServerProvider = { id: string; name: string; source: string; plans: ServerPlan[] };

export const serverProviders: ServerProvider[] = [
    {
        id: 'hetzner',
        name: 'Hetzner',
        source: 'https://www.hetzner.com/cloud/cost-optimized',
        plans: [
            { name: 'CX23', ramGb: 4, vcpu: 2, price: 5.99, currency: 'EUR' },
            { name: 'CX33', ramGb: 8, vcpu: 4, price: 8.99, currency: 'EUR' },
            { name: 'CX43', ramGb: 16, vcpu: 8, price: 16.49, currency: 'EUR' },
            { name: 'CX53', ramGb: 32, vcpu: 16, price: 29.99, currency: 'EUR' },
        ],
    },
    {
        id: 'vultr',
        name: 'Vultr',
        source: 'https://www.vultr.com/pricing/',
        plans: [
            { name: '2 vCPU, 4 GB', ramGb: 4, vcpu: 2, price: 20, currency: 'USD' },
            { name: '4 vCPU, 8 GB', ramGb: 8, vcpu: 4, price: 40, currency: 'USD' },
        ],
    },
    {
        id: 'digitalocean',
        name: 'DigitalOcean',
        source: 'https://www.digitalocean.com/pricing/droplets',
        plans: [
            { name: 'Basic 4 GB', ramGb: 4, vcpu: 2, price: 24, currency: 'USD' },
            { name: 'Basic 8 GB', ramGb: 8, vcpu: 4, price: 48, currency: 'USD' },
        ],
    },
    {
        id: 'linode',
        name: 'Akamai (Linode)',
        source: 'https://www.akamai.com/cloud/pricing/cpu',
        plans: [
            { name: 'Linode 4 GB', ramGb: 4, vcpu: 2, price: 24, currency: 'USD' },
            { name: 'Linode 8 GB', ramGb: 8, vcpu: 4, price: 48, currency: 'USD' },
        ],
    },
];

/** The smallest plan of each provider that has the memory. Providers without one are left out. */
export function serverOptions(i: Inputs): Array<{ provider: ServerProvider; plan: ServerPlan }> {
    const need = memoryNeeded(i);
    return serverProviders.flatMap((provider) => {
        const plan = provider.plans.find((p) => p.ramGb >= need);
        return plan ? [{ provider, plan }] : [];
    });
}

/** Backblaze B2 for backups: the first 10 GB are free, then $6.95 per TB. */
export const backupNote = {
    text: 'Backups to Backblaze B2 cost nothing for the first 10 GB, then $6.95 per TB.',
    source: 'https://www.backblaze.com/cloud-storage/pricing',
};

export function formatPrice(n: number, currency: 'USD' | 'EUR' = 'USD'): string {
    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency,
        minimumFractionDigits: n % 1 === 0 ? 0 : 2,
        maximumFractionDigits: 2,
    }).format(n);
}
