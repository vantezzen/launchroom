import { ArrowDown, Check, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { Screenshot } from '@/components/screenshot';
import { cn } from '@/lib/cn';

/*
 * Request analytics and the security center on the marketing pages: framed
 * screenshots (cut to the part that matters with `region`) and two static
 * pieces, what the edge keeps of a request and the rules behind an alert.
 */

type Region = { x: number; y: number; width: number; height: number };

/** Regions of the screenshots in lib/screenshots.json, in stored pixels. */
export const regions = {
    analyticsTop: { x: 0, y: 0, width: 1440, height: 800 },
    analyticsLists: { x: 272, y: 800, width: 1146, height: 510 },
    analyticsPhone: { x: 280, y: 130, width: 740, height: 660 },
    securityPhone: { x: 280, y: 160, width: 740, height: 660 },
    overviewChart: { x: 272, y: 340, width: 1146, height: 405 },
    overviewProjects: { x: 272, y: 760, width: 1146, height: 470 },
    securityTop: { x: 0, y: 0, width: 1440, height: 1125 },
    securityHero: { x: 272, y: 150, width: 1146, height: 290 },
    findingInvestigation: { x: 462, y: 690, width: 764, height: 430 },
    findingRules: { x: 462, y: 192, width: 764, height: 490 },
    findingFull: { x: 440, y: 80, width: 808, height: 1620 },
} satisfies Record<string, Region>;

/**
 * A large screenshot in the hero's frame: a soft outer frame around a rounded
 * image. `phoneRegion` shows a closer cut below 640 px, where the whole page
 * would be too small to read.
 */
export function ShotFrame({
    id,
    region,
    phoneRegion,
    sizes = '(min-width: 1200px) 1180px, 100vw',
    className,
}: {
    id: string;
    region?: Region;
    phoneRegion?: Region;
    sizes?: string;
    className?: string;
}) {
    const inner = '[&>div]:rounded-[14px] [&>div]:border [&>div]:border-border';
    return (
        <div className={cn('rounded-[20px] border border-border bg-frame p-1.5 shadow-float sm:p-2', className)}>
            <Screenshot
                id={id}
                region={region}
                caption={false}
                frameless
                sizes={sizes}
                className={cn(inner, phoneRegion && 'hidden sm:block')}
            />
            {phoneRegion ? (
                <Screenshot
                    id={id}
                    region={phoneRegion}
                    caption={false}
                    frameless
                    sizes="100vw"
                    className={cn(inner, 'sm:hidden')}
                />
            ) : null}
        </div>
    );
}

/** What the edge keeps of one request: the raw line on top, the counted facts below. */
export function EdgeReduction({ className }: { className?: string }) {
    const kept: Array<[string, string]> = [
        ['Path', '/products/:id'],
        ['Status', '200'],
        ['Referrer', 'l.instagram.com'],
        ['Client', 'Browser'],
    ];
    return (
        <div
            role="img"
            aria-label="One request as it arrives: GET /products/48213?utm_source=newsletter from 203.0.113.7 with a cookie, a full referrer URL and a browser user agent. What the edge counts: the path /products/:id, status 200, the referrer host l.instagram.com and the client class Browser. The address, query string, cookie and user agent are dropped."
            className={cn('overflow-hidden rounded-card border border-border bg-card shadow-card', className)}
        >
            <div aria-hidden="true">
                <div className="flex items-center justify-between border-b border-border px-5 py-3">
                    <p className="text-sm font-medium">Request at the edge</p>
                    <span className="type-small text-muted-foreground">fra-1</span>
                </div>
                <dl className="grid grid-cols-[88px_minmax(0,1fr)] gap-x-4 gap-y-2 px-5 py-4 font-mono text-[12.5px] leading-5">
                    <dt className="text-muted-foreground">Request</dt>
                    <dd className="truncate">
                        GET /products/48213<Dropped>?utm_source=newsletter</Dropped>
                    </dd>
                    <dt className="text-muted-foreground">Address</dt>
                    <dd>
                        <Dropped>203.0.113.7</Dropped>
                    </dd>
                    <dt className="text-muted-foreground">Cookie</dt>
                    <dd className="truncate">
                        <Dropped>session=8f2c…e41a</Dropped>
                    </dd>
                    <dt className="text-muted-foreground">Referer</dt>
                    <dd className="truncate">
                        https://l.instagram.com<Dropped>/?u=https%3A%2F%2Fshop…</Dropped>
                    </dd>
                    <dt className="text-muted-foreground">User agent</dt>
                    <dd className="truncate">
                        Mozilla<Dropped>/5.0 (Macintosh; Intel Mac OS X 14_6)…</Dropped>
                    </dd>
                </dl>
                <div className="flex items-center gap-2 border-y border-border bg-recessed px-5 py-2.5 type-small text-muted-foreground">
                    <ArrowDown className="size-3.5" aria-hidden="true" />
                    Counted per path, every 10 minutes
                </div>
                <ul className="grid grid-cols-2 gap-px bg-border">
                    {kept.map(([k, v]) => (
                        <li key={k} className="flex flex-col gap-0.5 bg-card px-5 py-3">
                            <span className="type-small text-muted-foreground">{k}</span>
                            <span className="truncate font-mono text-[13px]">{v}</span>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}

function Dropped({ children }: { children: ReactNode }) {
    return <span className="text-muted-foreground/70 line-through decoration-status-error/70">{children}</span>;
}

const rules: Array<[string, string]> = [
    ['Runs in a live deployment', 'Previews and old releases don’t count'],
    ['Can run while requests are served', 'Not a dev dependency or browser-only code'],
    ['High or critical severity', 'From the advisory’s rating or CVSS score'],
    ['A fixed version exists', 'So there is something to do'],
    ['Reachable over the network', 'From the attack vector of the advisory'],
    ['The service has a public domain', 'Workers and databases are listed quietly'],
];

/** The "Action needed" rules as a checklist (docs: security/vulnerabilities). */
export function ActionRules({ className }: { className?: string }) {
    return (
        <div className={cn('overflow-hidden rounded-card border border-border bg-card shadow-card', className)}>
            <div className="flex items-center justify-between gap-4 border-b border-border px-5 py-4">
                <p className="text-sm font-medium">Action needed when all of these hold</p>
                <span className="inline-flex h-6 shrink-0 items-center gap-1.5 rounded-full bg-status-error-soft pr-2.5 pl-2 type-label text-status-error">
                    <X className="size-3" strokeWidth={2.5} aria-hidden="true" />
                    Notifies
                </span>
            </div>
            <ul className="flex flex-col px-5 py-2">
                {rules.map(([rule, why]) => (
                    <li key={rule} className="flex gap-3 border-b border-border py-3 last:border-b-0">
                        <span className="mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full bg-status-ok text-white dark:text-black">
                            <Check className="size-2.5" strokeWidth={3} aria-hidden="true" />
                        </span>
                        <span className="flex min-w-0 flex-col">
                            <span className="text-[14px] leading-5 font-medium">{rule}</span>
                            <span className="type-small text-muted-foreground">{why}</span>
                        </span>
                    </li>
                ))}
            </ul>
            <div className="flex flex-col gap-1 border-t border-border bg-recessed px-5 py-3 type-small text-muted-foreground">
                <span>
                    A flaw that is <span className="font-medium text-foreground">known to be exploited</span> only needs
                    the first two.
                </span>
                <span>Everything else is listed under Other findings and never notifies.</span>
            </div>
        </div>
    );
}
