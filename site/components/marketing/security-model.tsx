import type { CSSProperties, ReactNode } from 'react';
import { ArrowRight, Check, Globe, PackageCheck, ShieldCheck, X } from 'lucide-react';
import { Moment } from '@/components/marketing/moments';
import { cn } from '@/lib/cn';

/*
 * The landing page's security picture, in the canvas style of the product
 * moments: three requests reach the web firewall, the normal one goes through
 * to the app, two attacks stop there. `SecurityUpdate` is the finding next to it:
 * a package with a known flaw and the button that updates it. Colour only marks
 * passed and blocked, always next to an icon.
 */

const at = (ms: number) => ({ '--d': `${ms}ms` }) as CSSProperties;

const requests: Array<{ path: string; verdict: 'pass' | 'block'; note: string }> = [
    { path: 'GET /checkout', verdict: 'pass', note: 'Passed' },
    { path: "GET /search?q=' OR 1=1--", verdict: 'block', note: 'SQL injection' },
    { path: 'GET /.env', verdict: 'block', note: 'Scanner' },
];

function Card({ className, children }: { className?: string; children: ReactNode }) {
    return <div className={cn('rounded-card border border-border bg-card shadow-card', className)}>{children}</div>;
}

export function SecurityMoment({ className }: { className?: string }) {
    return (
        <Moment
            replay
            threshold={0.4}
            label="Three requests reach the web firewall. A normal request to the checkout goes through to the shop. A SQL injection attempt and a scanner looking for .env are blocked."
            className={cn(
                'relative overflow-hidden rounded-sheet border border-border bg-background shadow-float',
                className,
            )}
        >
            <div className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px]" />
            <div className="relative grid grid-cols-1 items-center gap-4 p-4 sm:p-10 md:grid-cols-[minmax(0,1.15fr)_minmax(0,0.9fr)_minmax(0,1fr)] md:gap-x-0 md:gap-y-3">
                <ul className="flex flex-col gap-2.5">
                    {requests.map((r, i) => (
                        <li key={r.path} className="relative md:pr-6">
                            <div className="lr-from-left" style={at(100 + i * 380)}>
                                <Card className="flex items-center gap-2.5 px-3 py-2.5">
                                    {r.verdict === 'pass' ? (
                                        <span
                                            className="lr-pop-in grid size-5 shrink-0 place-items-center rounded-full bg-status-ok-soft text-status-ok"
                                            style={at(800 + i * 380)}
                                        >
                                            <Check className="size-3" strokeWidth={3} />
                                        </span>
                                    ) : (
                                        <span
                                            className="lr-pop-in grid size-5 shrink-0 place-items-center rounded-full bg-status-error-soft text-status-error"
                                            style={at(800 + i * 380)}
                                        >
                                            <X className="size-3" strokeWidth={3} />
                                        </span>
                                    )}
                                    <span className="min-w-0 flex-1 truncate font-mono text-[12px]">{r.path}</span>
                                    <span
                                        className={cn(
                                            'lr-swap-in shrink-0 type-small',
                                            r.verdict === 'pass' ? 'text-muted-foreground' : 'text-status-error',
                                        )}
                                        style={at(850 + i * 380)}
                                    >
                                        {r.note}
                                    </span>
                                </Card>
                            </div>
                            <span
                                className="lr-grow-x absolute top-1/2 right-0 hidden h-[1.5px] w-6 bg-foreground/35 md:block"
                                style={at(400 + i * 380)}
                            />
                        </li>
                    ))}
                </ul>

                <div className="relative flex items-center self-stretch md:pr-6">
                    <Card className="relative z-10 flex w-full flex-col justify-center gap-3 self-stretch p-4">
                        <div className="flex items-center gap-3">
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border">
                                <ShieldCheck className="size-[18px]" />
                            </span>
                            <span className="flex min-w-0 flex-col">
                                <span className="text-[14px] leading-5 font-semibold">Web firewall</span>
                                <span className="type-small text-muted-foreground">On by default</span>
                            </span>
                        </div>
                        <p className="lr-swap-in type-small text-muted-foreground" style={at(1750)}>
                            2 blocked, 1 passed
                        </p>
                    </Card>
                    <span
                        className="lr-grow-x absolute top-1/2 right-0 hidden h-[1.5px] w-6 bg-status-ok md:block"
                        style={at(1000)}
                    />
                </div>

                <Card className="flex items-center gap-3 p-4">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border">
                        <Globe className="size-[18px]" />
                    </span>
                    <span className="flex min-w-0 flex-col">
                        <span className="text-[14px] leading-5 font-semibold">acme-store</span>
                        <span className="flex items-center gap-1.5 type-small text-muted-foreground">
                            <span className="size-2 rounded-full bg-status-ok" />
                            Live
                        </span>
                    </span>
                </Card>
            </div>
        </Moment>
    );
}

export function SecurityUpdate({ className }: { className?: string }) {
    return (
        <div
            role="img"
            aria-label="A security finding for the shop: lodash 4.17.21 has a known flaw that 4.18.0 fixes. A button updates it."
            className={cn('rounded-sheet border border-border bg-card shadow-float', className)}
        >
            <div aria-hidden="true" className="flex flex-col gap-5 p-5 sm:flex-row sm:items-center sm:p-6">
                <span className="flex min-w-0 flex-1 items-center gap-4">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-[12px] bg-status-error-soft text-status-error">
                        <PackageCheck className="size-5" />
                    </span>
                    <span className="flex min-w-0 flex-col gap-1">
                        <span className="text-[16px] leading-6 font-semibold tracking-[-0.01em]">
                            lodash has a known security flaw
                        </span>
                        <span className="flex flex-wrap items-center gap-x-2 text-[14px] text-muted-foreground">
                            <span className="font-mono text-[13px]">4.17.21</span>
                            <ArrowRight className="size-3.5" />
                            <span className="font-mono text-[13px] text-foreground">4.18.0</span>
                            fixes it
                        </span>
                    </span>
                </span>
                <span className="flex h-10 shrink-0 items-center justify-center rounded-control bg-foreground px-5 text-[14px] font-medium text-background">
                    Update now
                </span>
            </div>
        </div>
    );
}
