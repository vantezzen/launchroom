import {
    Archive,
    Bell,
    ChartNoAxesColumn,
    Check,
    Database,
    GitCommitHorizontal,
    GitPullRequest,
    Globe,
    Lock,
    ShieldCheck,
    ShoppingBag,
    X,
} from 'lucide-react';
import Image from 'next/image';
import type { CSSProperties, ReactNode } from 'react';
import { LogoMark } from '@/components/logo';
import { ButtonLink } from '@/components/marketing/button';
import { Device, type DeviceRender } from '@/components/marketing/device';
import { Moment } from '@/components/marketing/moments';
import { ProductionTraffic } from '@/components/marketing/reasons';
import { Container } from '@/components/marketing/section';
import { cn } from '@/lib/cn';

/*
 * The landing page follows one shop, acme-store, from its first push to its
 * full recovery (docs/21-website.md). `Chapter` is one step of that story: a
 * thread runs into its label, so the sections read as one line. The pictures
 * play once in view with the shared `.lr-in` / `.lr-grow-*` classes.
 */
export const at = (ms: number) => ({ '--d': `${ms}ms` }) as CSSProperties;
export const dots =
    'absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px] opacity-60';
export const stage = 'relative overflow-hidden rounded-sheet border border-border bg-background shadow-float';

export function Chapter({
    id,
    when,
    title,
    text,
    tone = 'plain',
    children,
    after,
}: {
    id: string;
    when: string;
    title: string;
    text: ReactNode;
    tone?: 'plain' | 'frame';
    children: ReactNode;
    after?: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className={cn('pb-20 sm:pb-24', tone === 'frame' && 'border-y border-border bg-frame')}
        >
            <div className="lr-thread flex flex-col items-center">
                <span aria-hidden="true" className="relative block h-28 w-0.5 bg-border sm:h-40">
                    <span className="lr-thread-line absolute inset-0 bg-linear-to-b from-border-strong to-foreground" />
                    <span className="lr-thread-tip absolute inset-0">
                        <span className="absolute -bottom-1 left-1/2 size-2.5 -translate-x-1/2 rounded-full bg-foreground" />
                    </span>
                </span>
                <p className="lr-thread-label rounded-full border border-foreground bg-card px-4 py-1.5 text-[14px] font-medium">
                    {when}
                </p>
            </div>
            <Container>
                <div className="mx-auto mt-4 flex max-w-[660px] flex-col items-center gap-4 text-center">
                    <h2 id={id} className="mt-2 type-section text-balance">
                        {title}
                    </h2>
                    <p className="type-lead text-pretty text-muted-foreground">{text}</p>
                </div>
                <div className="mt-12">{children}</div>
                {after ? <div className="mt-8 flex flex-wrap justify-center gap-x-6 gap-y-3">{after}</div> : null}
            </Container>
        </section>
    );
}

function Tile({ icon, name, delay, children }: { icon: ReactNode; name: string; delay: number; children: ReactNode }) {
    return (
        <div
            className="lr-in flex min-w-0 flex-col justify-between gap-3 rounded-card border border-border bg-card p-3.5 shadow-card sm:p-4"
            style={at(delay)}
        >
            <span className="flex items-center gap-2 text-[14px] font-semibold">
                {icon}
                {name}
            </span>
            <span className="flex h-7 items-center text-[13px] text-muted-foreground">{children}</span>
        </div>
    );
}

const icon = 'size-4 shrink-0';
const spark = [5, 7, 6, 9, 8, 11, 10, 14, 12, 16, 15, 20];

/** The app in the middle, the parts launchroom adds to it around it. */
export function ManagedStage({ className }: { className?: string }) {
    const left = [
        <Tile key="https" name="HTTPS" icon={<Lock className={icon} />} delay={200}>
            <span className="truncate rounded-full border border-border px-2 py-0.5 font-mono text-[11px] text-foreground">
                https://acme-store.com
            </span>
        </Tile>,
        <Tile key="backups" name="Backups" icon={<Archive className={icon} />} delay={440}>
            <span className="flex gap-1.5">
                {[0, 1, 2, 3, 4, 5, 6].map((d) => (
                    <span
                        key={d}
                        className={cn(
                            'size-[18px] items-center justify-center rounded-[5px] bg-status-ok',
                            d > 4 ? 'hidden sm:flex' : 'flex',
                        )}
                    >
                        <Check className="size-3 text-white dark:text-black" strokeWidth={3} />
                    </span>
                ))}
            </span>
        </Tile>,
        <Tile key="previews" name="Previews" icon={<GitPullRequest className={icon} />} delay={680}>
            <span className="flex gap-1.5 font-mono text-[11px] text-signal">
                <span className="rounded-full bg-signal-soft px-2 py-0.5 whitespace-nowrap">pr-142</span>
                <span className="hidden rounded-full bg-signal-soft px-2 py-0.5 sm:inline">pr-143</span>
            </span>
        </Tile>,
    ];
    const right = [
        <Tile key="firewall" name="Firewall" icon={<ShieldCheck className={icon} />} delay={320}>
            <span className="flex items-center gap-1.5">
                <X className="size-3.5 text-status-error" strokeWidth={2.5} />
                312 blocked
            </span>
        </Tile>,
        <Tile key="analytics" name="Analytics" icon={<ChartNoAxesColumn className={icon} />} delay={560}>
            <span className="flex h-full items-end gap-[3px]">
                {spark.map((h, i) => (
                    <span key={i} className="w-[7px] rounded-t-[2px] bg-chart-1" style={{ height: `${h * 1.3}px` }} />
                ))}
            </span>
        </Tile>,
        <Tile key="alerts" name="Alerts" icon={<Bell className={icon} />} delay={800}>
            <span className="truncate rounded-[8px] bg-recessed px-2 py-1 text-foreground">Disk is 85% full</span>
        </Tile>,
    ];
    const wire = (side: string) => (
        <div aria-hidden="true" className="hidden w-14 flex-col justify-around self-stretch lg:flex">
            {[380, 620, 860].map((d) => (
                <span
                    key={side + d}
                    className="lr-grow-x block h-[1.5px] w-full bg-border-strong"
                    style={{ ...at(d - 250), transformOrigin: side === 'left' ? 'right' : 'left' }}
                />
            ))}
        </div>
    );
    return (
        <Moment
            replay
            threshold={0.25}
            className={cn(stage, className)}
            label="The acme-store app runs on your server. launchroom adds HTTPS, daily backups, previews, a web firewall, analytics and alerts around it."
        >
            <div className={dots} />
            <div className="relative grid grid-cols-2 gap-3 p-4 sm:p-8 lg:grid-cols-[minmax(0,1fr)_auto_minmax(0,1.15fr)_auto_minmax(0,1fr)] lg:gap-0 lg:p-10">
                <div className="flex flex-col gap-3 max-lg:order-2 lg:gap-4">{left}</div>
                {wire('left')}
                <div className="col-span-2 flex flex-col items-center justify-center rounded-sheet border border-border bg-card px-6 pt-7 pb-6 shadow-card max-lg:order-1 lg:col-span-1">
                    <span className="flex size-12 items-center justify-center rounded-[14px] bg-foreground text-background">
                        <ShoppingBag className="size-6" />
                    </span>
                    <span className="mt-3 text-[18px] font-semibold tracking-[-0.02em]">acme-store</span>
                    <span className="mt-1 flex items-center gap-1.5 text-[13px]">
                        <span className="size-2 rounded-full bg-status-ok" />
                        Live
                    </span>
                    <Device render="server" width={250} fluid sizes="250px" className="-mt-5 -mb-6" />
                    <span className="flex items-center gap-1.5 text-[13px] text-muted-foreground">
                        <LogoMark className="size-3.5" />
                        launchroom on your server
                    </span>
                </div>
                {wire('right')}
                <div className="flex flex-col gap-3 max-lg:order-3 lg:gap-4">{right}</div>
            </div>
        </Moment>
    );
}

const products = [
    ['sneaker', 'Runner', '€89'],
    ['lamp', 'Table lamp', '€54'],
    ['mug', 'Coffee mug', '€19'],
];

/** A drawn browser window with the shop in it. The product pictures are our own renders. */
function ShopWindow({ address, className }: { address: string; className?: string }) {
    return (
        <div className={cn('overflow-hidden rounded-card border border-border bg-card shadow-float', className)}>
            <div className="flex items-center gap-3 border-b border-border bg-recessed px-3.5 py-2.5">
                <span className="flex gap-1.5">
                    {[0, 1, 2].map((d) => (
                        <span key={d} className="size-2.5 rounded-full bg-border-strong" />
                    ))}
                </span>
                <span className="flex min-w-0 flex-1 items-center justify-center gap-1.5 rounded-full border border-border bg-card px-3 py-1 text-[12px]">
                    <Lock className="size-3 text-status-ok" />
                    <span className="truncate">{address}</span>
                </span>
            </div>
            <div className="p-4 sm:p-5">
                <div className="flex items-center justify-between">
                    <span className="text-[15px] font-semibold tracking-[-0.02em]">Acme Store</span>
                    <ShoppingBag className="size-4" />
                </div>
                <div className="mt-4 grid grid-cols-3 gap-2.5 sm:gap-3">
                    {products.map(([picture, name, price]) => (
                        <span key={picture} className="flex min-w-0 flex-col">
                            <Image
                                src={`/marketing/shop/${picture}.webp`}
                                alt=""
                                width={440}
                                height={550}
                                sizes="(min-width: 640px) 200px, 30vw"
                                className="block aspect-[4/5] w-full rounded-[10px] object-cover"
                            />
                            <span className="mt-2 truncate text-[12px] font-medium sm:text-[13px]">{name}</span>
                            <span className="text-[12px] text-muted-foreground tabular-nums">{price}</span>
                        </span>
                    ))}
                </div>
            </div>
        </div>
    );
}

/** A push in the terminal, the steps launchroom takes, the shop in the browser. */
export function PushStage({ className }: { className?: string }) {
    const steps = [
        ['Next.js found', '2s'],
        ['Built', '48s'],
        ['Health check passed', '3s'],
        ['Online', '1s'],
    ];
    return (
        <Moment
            replay
            threshold={0.3}
            className={cn(stage, className)}
            label="git push in a terminal. launchroom detects Next.js, builds the app, checks its health and puts the shop online at acme-store.com."
        >
            <div className={dots} />
            <div className="relative grid items-center gap-5 p-5 sm:p-10 lg:grid-cols-[minmax(0,4fr)_minmax(0,6fr)] lg:gap-8">
                <div className="flex flex-col gap-4">
                    <div className="rounded-card border border-border bg-[#0f0f0f] p-4 font-mono text-[13px] leading-6 text-[#ededed] shadow-float sm:p-5">
                        <span className="text-[#8f8f8f]">acme-store $ </span>
                        <span className="lr-typed inline-block" style={at(250)}>
                            git push
                        </span>
                    </div>
                    <div className="rounded-card border border-border bg-card shadow-float">
                        <div className="flex items-center gap-2.5 border-b border-border px-4 py-3 text-[13px] font-medium">
                            <GitCommitHorizontal className="size-4 text-muted-foreground" />
                            New product page
                        </div>
                        <ul className="flex flex-col gap-2.5 px-4 py-3.5 text-[13px]">
                            {steps.map(([name, time], i) => (
                                <li key={name} className="lr-in flex items-center gap-2.5" style={at(950 + i * 220)}>
                                    <span className="flex size-4 items-center justify-center rounded-full bg-status-ok text-white dark:text-black">
                                        <Check className="size-2.5" strokeWidth={3} />
                                    </span>
                                    <span className="flex-1">{name}</span>
                                    <span className="text-muted-foreground tabular-nums">{time}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
                <div className="lr-in" style={at(1750)}>
                    <ShopWindow address="acme-store.com" />
                </div>
            </div>
        </Moment>
    );
}

/** The alert as Slack shows it, with the text and the button launchroom sends (SlackSender.php). */
function SlackMessage() {
    return (
        <div
            className="lr-in overflow-hidden rounded-card border border-border bg-white text-[#1d1c1d] shadow-float dark:bg-[#1a1d21] dark:text-[#d1d2d3]"
            style={at(2850)}
        >
            <div className="flex items-center justify-between bg-[#3f0e40] px-4 py-2 text-[13px] text-white">
                <span className="font-bold"># deployments</span>
                <span className="text-[12px] text-white/75">Slack</span>
            </div>
            <div className="flex gap-2.5 px-4 py-3.5">
                <span className="flex size-9 shrink-0 items-center justify-center rounded-[6px] bg-black text-white">
                    <LogoMark className="size-5" />
                </span>
                <div className="min-w-0 flex-1 text-[14px] leading-[1.45]">
                    <p className="flex items-center gap-1.5">
                        <span className="font-bold">launchroom</span>
                        <span className="rounded-[3px] bg-[#1d1c1d]/10 px-1 text-[10px] leading-[15px] font-medium dark:bg-white/15">
                            APP
                        </span>
                        <span className="text-[12px] text-[#616061] dark:text-[#ababad]">18:42</span>
                    </p>
                    <p className="font-bold">⚠️ web was rolled back in production</p>
                    <p>It kept crashing after the deploy. The previous version is live again.</p>
                    <p className="mt-1 text-[12px] text-[#616061] dark:text-[#ababad]">acme-store / production / web</p>
                    <span className="mt-2 inline-block rounded-[4px] border border-[#1d1c1d]/30 px-3 py-1 text-[13px] font-bold dark:border-white/30">
                        Open in launchroom
                    </span>
                </div>
            </div>
        </div>
    );
}

/** A broken release: visitors stay on the version that works. */
export function RollbackStage({ className }: { className?: string }) {
    return (
        <Moment
            replay
            threshold={0.35}
            className={cn(stage, className)}
            label="Version 43 crashes at checkout. launchroom goes back to version 42, visitors keep using the shop, and a message names the line that broke."
        >
            <div className={dots} />
            <div className="relative grid items-center gap-5 p-5 sm:p-10 lg:grid-cols-[minmax(0,6fr)_minmax(0,5fr)] lg:gap-[72px]">
                <ShopWindow address="acme-store.com" />
                <div className="flex flex-col gap-3">
                    <div className="relative flex items-center gap-3 rounded-card border-[1.5px] border-status-ok bg-card p-4 shadow-card">
                        <span
                            className="lr-swap-in absolute bottom-full left-1/2 h-5 w-[1.5px] bg-status-ok lg:hidden"
                            style={at(2100)}
                        />
                        <span className="absolute top-1/2 right-full hidden h-[1.5px] w-[72px] lg:block">
                            <span className="lr-grow-x block size-full bg-status-ok" style={at(2100)} />
                        </span>
                        <span className="flex size-9 items-center justify-center rounded-full bg-status-ok text-white dark:text-black">
                            <Check className="size-4" strokeWidth={3} />
                        </span>
                        <span className="flex flex-1 flex-col">
                            <span className="text-[15px] font-semibold">Version 42</span>
                            <span className="text-[13px] text-muted-foreground">Saved cards</span>
                        </span>
                        <span className="lr-pop-in text-[13px] font-medium text-status-ok" style={at(2400)}>
                            Live again
                        </span>
                    </div>
                    <div
                        className="lr-in flex flex-col gap-3 rounded-card border border-border bg-card p-4 shadow-card"
                        style={at(200)}
                    >
                        <span className="flex items-center gap-3">
                            <span
                                className="lr-pop-in flex size-9 items-center justify-center rounded-full bg-status-error-soft text-status-error"
                                style={at(1350)}
                            >
                                <X className="size-4" strokeWidth={3} />
                            </span>
                            <span className="flex flex-1 flex-col">
                                <span className="text-[15px] font-semibold">Version 43</span>
                                <span className="text-[13px] text-muted-foreground">Gift cards at checkout</span>
                            </span>
                            <span className="relative text-[13px] font-medium">
                                <span
                                    className="lr-swap-out absolute right-0 text-muted-foreground opacity-0"
                                    style={at(1300)}
                                >
                                    Live
                                </span>
                                <span className="lr-swap-in text-status-error" style={at(1400)}>
                                    Crashed
                                </span>
                            </span>
                        </span>
                        <span
                            className="lr-in truncate rounded-[8px] bg-recessed px-3 py-2 font-mono text-[12px]"
                            style={at(1550)}
                        >
                            GIFT_CARD_KEY is not set
                        </span>
                    </div>
                    <SlackMessage />
                </div>
            </div>
        </Moment>
    );
}

function Load({ icon: name, children, delay }: { icon: ReactNode; children: ReactNode; delay: number }) {
    return (
        <span
            className="lr-in flex items-center gap-1.5 rounded-full border border-border bg-card px-3 py-1 text-[13px] shadow-card"
            style={at(delay)}
        >
            {name}
            {children}
        </span>
    );
}

/** The old server is off; a new one gets the apps and the data back from storage. */
export function RecoveryStage({ className }: { className?: string }) {
    const arrow = (delay: number) => (
        <span className="flex h-8 justify-center sm:h-auto sm:w-full sm:self-center" aria-hidden="true">
            <span
                className="lr-grow-x hidden w-full border-t-[1.5px] border-dashed border-signal sm:block"
                style={at(delay)}
            />
            <span className="block h-full border-l-[1.5px] border-dashed border-signal sm:hidden" />
        </span>
    );
    return (
        <Moment
            replay
            threshold={0.4}
            className={cn(stage, className)}
            label="A server is offline. Its last backup is in S3-compatible storage. A new server gets the web app, the database and the uploads back from it."
        >
            <div className={dots} />
            <div className="relative grid gap-2 p-6 sm:grid-cols-[minmax(0,5fr)_minmax(20px,2fr)_minmax(0,4fr)_minmax(20px,2fr)_minmax(0,5fr)] sm:p-10">
                <div className="flex flex-col items-center text-center">
                    <Device
                        render="server"
                        state="off"
                        width={260}
                        fluid
                        sizes="260px"
                        className="opacity-45 grayscale"
                    />
                    <span className="font-mono text-[13px] font-medium">vps-1</span>
                    <span className="mt-1 flex items-center gap-1.5 text-[13px] text-status-error">
                        <X className="size-3.5" strokeWidth={2.5} />
                        Disk failed
                    </span>
                </div>
                {arrow(300)}
                <div className="flex flex-col items-center justify-center text-center">
                    <span className="flex size-20 items-center justify-center rounded-[22px] border border-border bg-card shadow-float">
                        <Archive className="size-8" strokeWidth={1.5} />
                    </span>
                    <span className="mt-3 text-[15px] font-semibold">Latest backup</span>
                    <span className="text-[13px] text-muted-foreground">Encrypted, in your own bucket</span>
                </div>
                {arrow(800)}
                <div className="flex flex-col items-center text-center">
                    <Device render="server" width={260} fluid sizes="260px" />
                    <span className="font-mono text-[13px] font-medium">vps-2</span>
                    <span className="mt-3 flex flex-wrap justify-center gap-2">
                        <Load delay={1300} icon={<Globe className="size-3.5" />}>
                            web
                        </Load>
                        <Load delay={1550} icon={<Database className="size-3.5" />}>
                            postgres
                        </Load>
                        <Load delay={1800} icon={<Archive className="size-3.5" />}>
                            uploads
                        </Load>
                    </span>
                </div>
            </div>
        </Moment>
    );
}

const hosts: { name: string; note: string; render: DeviceRender }[] = [
    { name: 'A VPS', note: 'Hetzner, netcup, DigitalOcean, AWS', render: 'server' },
    { name: 'A mini PC', note: 'In your home or office', render: 'nuc' },
    { name: 'An old computer', note: 'The one you no longer use', render: 'tower' },
];

/** Where launchroom runs: three kinds of machine. */
export function HostChoice({ className }: { className?: string }) {
    return (
        <ul className={cn('grid gap-3 sm:grid-cols-3 sm:gap-5', className)}>
            {hosts.map(({ name, note, render }) => (
                <li
                    key={name}
                    className="flex items-center gap-4 rounded-card border border-border bg-card px-4 py-3 shadow-card sm:flex-col sm:gap-0 sm:px-5 sm:pt-4 sm:pb-6 sm:text-center"
                >
                    <span className="flex w-24 shrink-0 items-center justify-center sm:h-32 sm:w-[190px]">
                        <Device render={render} width={190} fluid sizes="190px" />
                    </span>
                    <span className="flex flex-col">
                        <span className="text-[15px] font-semibold">{name}</span>
                        <span className="text-[13px] text-muted-foreground">{note}</span>
                    </span>
                </li>
            ))}
        </ul>
    );
}

/** The case study's teaser: a dark card, set apart from the made-up shop, with our own numbers. */
export function ProductionCard({ className }: { className?: string }) {
    const figures = [
        ['8', 'projects on this server'],
        ['90', 'requests a second on average'],
        ['13M', 'on the busiest day'],
        ['60%', 'of its memory in use'],
    ];
    return (
        <div
            className={cn(
                'dark overflow-hidden rounded-[24px] border border-border bg-background text-foreground shadow-float',
                className,
            )}
        >
            <div className="grid gap-10 p-6 sm:p-12 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:gap-14">
                <div className="flex flex-col items-start">
                    <p className="flex items-center gap-2 rounded-full border border-border-strong px-3 py-1 text-[13px] font-medium">
                        <span aria-hidden="true" className="size-2 rounded-full bg-status-ok" />
                        In production
                    </p>
                    <h2
                        id="own-title"
                        className="mt-6 text-[30px] leading-[1.12] font-semibold tracking-[-0.035em] text-balance sm:text-[40px]"
                    >
                        See how we handled 234M requests on a €12 VPS with launchroom.
                    </h2>
                    <p className="mt-5 text-[16px] leading-7 text-pretty text-muted-foreground">
                        At vantezzen, we already deploy dozens of projects to production with launchroom. We keep adding
                        more, without the pain of self-hosting.
                    </p>
                    <ButtonLink href="/case-study" className="mt-8">
                        Read the case study
                    </ButtonLink>
                </div>
                <div className="flex min-w-0 flex-col gap-8">
                    <dl className="grid grid-cols-2 gap-x-6 gap-y-7 sm:grid-cols-4">
                        {figures.map(([value, label]) => (
                            <div key={label} className="flex flex-col-reverse justify-end gap-2">
                                <dt className="text-[13px] leading-5 text-muted-foreground">{label}</dt>
                                <dd className="text-[30px] leading-none font-semibold tracking-[-0.04em]">{value}</dd>
                            </div>
                        ))}
                    </dl>
                    <ProductionTraffic />
                </div>
            </div>
        </div>
    );
}
