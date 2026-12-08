import type { ReactNode } from 'react';
import { Check, Globe, PackageCheck, ShieldCheck, X } from 'lucide-react';
import { cn } from '@/lib/cn';

/*
 * The landing page's security picture, in the canvas style of the product
 * moments: three requests reach the web firewall, the normal one goes through
 * to the app, two attacks stop there. Two projects sit next to each other,
 * each on its own network, and an alert asks for a package update. Colour only marks passed and blocked, always next
 * to an icon.
 */

const requests: Array<{ path: string; verdict: 'pass' | 'block'; note: string }> = [
    { path: 'GET /checkout', verdict: 'pass', note: 'Passed' },
    { path: "GET /search?q=' OR 1=1--", verdict: 'block', note: 'SQL injection' },
    { path: 'GET /.env', verdict: 'block', note: 'Scanner' },
];

function Card({ className, children }: { className?: string; children: ReactNode }) {
    return <div className={cn('rounded-card border border-border bg-card shadow-card', className)}>{children}</div>;
}

function Project({ name, domain, className }: { name: string; domain: string; className?: string }) {
    return (
        <div className={cn('rounded-[14px] border border-dashed border-border-strong p-2', className)}>
            <p className="px-1.5 pb-1.5 font-mono text-[11px] text-muted-foreground">{name} network</p>
            <Card className="flex items-center gap-3 p-3">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-[10px] border border-border">
                    <Globe className="size-4" />
                </span>
                <span className="flex min-w-0 flex-col">
                    <span className="text-[14px] leading-5 font-semibold">{name}</span>
                    <span className="flex items-center gap-1.5 type-small text-muted-foreground">
                        <span className="size-2 rounded-full bg-status-ok" />
                        Live
                        <span className="truncate">{domain}</span>
                    </span>
                </span>
            </Card>
        </div>
    );
}

export function SecurityMoment({ className }: { className?: string }) {
    return (
        <div
            role="img"
            aria-label="Three requests reach the web firewall. A normal request to the checkout goes through to the shop. A SQL injection attempt and a scanner looking for .env are blocked. The shop and the blog each run on their own network. An alert says the shop uses lodash 4.17.20, which has a known flaw fixed in 4.17.21."
            className={cn(
                'relative overflow-hidden rounded-sheet border border-border bg-background shadow-float',
                className,
            )}
        >
            <div className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px]" />
            <div
                aria-hidden="true"
                className="relative grid grid-cols-1 items-center gap-4 p-4 sm:p-10 md:grid-cols-[minmax(0,1.15fr)_minmax(0,0.9fr)_minmax(0,1fr)] md:gap-x-0 md:gap-y-3"
            >
                <ul className="flex flex-col gap-2.5">
                    {requests.map((r) => (
                        <li key={r.path} className="relative md:pr-6">
                            <Card className="flex items-center gap-2.5 px-3 py-2.5">
                                {r.verdict === 'pass' ? (
                                    <span className="grid size-5 shrink-0 place-items-center rounded-full bg-status-ok-soft text-status-ok">
                                        <Check className="size-3" strokeWidth={3} />
                                    </span>
                                ) : (
                                    <span className="grid size-5 shrink-0 place-items-center rounded-full bg-status-error-soft text-status-error">
                                        <X className="size-3" strokeWidth={3} />
                                    </span>
                                )}
                                <span className="min-w-0 flex-1 truncate font-mono text-[12px]">{r.path}</span>
                                <span
                                    className={cn(
                                        'shrink-0 type-small',
                                        r.verdict === 'pass' ? 'text-muted-foreground' : 'text-status-error',
                                    )}
                                >
                                    {r.note}
                                </span>
                            </Card>
                            <span className="absolute top-1/2 right-0 hidden h-[1.5px] w-6 bg-foreground/35 md:block" />
                        </li>
                    ))}
                </ul>

                <div className="relative flex items-center md:pr-6">
                    <Card className="relative z-10 flex w-full flex-col gap-3 p-4">
                        <div className="flex items-center gap-3">
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border">
                                <ShieldCheck className="size-[18px]" />
                            </span>
                            <span className="flex min-w-0 flex-col">
                                <span className="text-[14px] leading-5 font-semibold">Web firewall</span>
                                <span className="type-small text-muted-foreground">On by default</span>
                            </span>
                        </div>
                        <p className="type-small text-muted-foreground">2 blocked, 1 passed</p>
                    </Card>
                    <span className="absolute top-1/2 right-0 hidden h-[1.5px] w-6 bg-foreground/35 md:block" />
                </div>

                <Project name="shop" domain="acme-store.com" />
                <div className="order-last md:order-none md:col-span-2 md:pr-6">
                    <Card className="flex items-center gap-3 p-3">
                        <span className="flex size-8 shrink-0 items-center justify-center rounded-[10px] border border-border">
                            <PackageCheck className="size-4" />
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className="text-[14px] leading-5 font-semibold">Security update for shop</span>
                            <span className="truncate type-small text-muted-foreground">
                                lodash 4.17.20 has a known flaw, fixed in 4.17.21
                            </span>
                        </span>
                        <span className="shrink-0 rounded-full bg-status-error-soft px-2 py-0.5 text-[12px] font-medium text-status-error">
                            Action needed
                        </span>
                    </Card>
                </div>
                <Project name="blog" domain="blog.acme.com" />
            </div>
        </div>
    );
}
