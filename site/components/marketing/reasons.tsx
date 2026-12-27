import { Check, FileText, Folder } from 'lucide-react';
import type { CSSProperties, ReactNode } from 'react';
import { LogoMark } from '@/components/logo';
import { Device } from '@/components/marketing/device';
import { Moment } from '@/components/marketing/moments';
import { MoreLink } from '@/components/marketing/section';
import { cn } from '@/lib/cn';

/*
 * Landing page cards: a small picture on top, the claim below. The pictures
 * play once in view with the shared `.lr-in` and `.lr-grow-x` classes.
 */
const at = (ms: number) => ({ '--d': `${ms}ms` }) as CSSProperties;

export function PictureCard({
    title,
    children,
    picture,
    more,
}: {
    title: string;
    children: ReactNode;
    picture: ReactNode;
    more?: { href: string; text: string };
}) {
    return (
        <li className="flex flex-col overflow-hidden rounded-sheet border border-border bg-card shadow-card">
            <div className="flex h-[232px] items-center justify-center border-b border-border bg-recessed p-5">
                {picture}
            </div>
            <div className="flex flex-1 flex-col gap-2 p-6">
                <h3 className="text-[18px] leading-6 font-semibold tracking-[-0.02em]">{title}</h3>
                <p className="text-[15px] leading-6 text-muted-foreground">{children}</p>
                {more ? (
                    <div className="mt-auto pt-3">
                        <MoreLink href={more.href}>{more.text}</MoreLink>
                    </div>
                ) : null}
            </div>
        </li>
    );
}

export function SmallServerPicture() {
    return (
        <Moment
            className="flex w-full max-w-[280px] flex-col items-center gap-4"
            label="A small server with 2 vCPU and 4 GB of memory."
        >
            <Device render="server" width={210} fluid sizes="210px" className="-my-4" />
            <div className="flex gap-2">
                {['2 vCPU', '4 GB memory'].map((s, i) => (
                    <span
                        key={s}
                        className="lr-in rounded-full border border-border bg-card px-3 py-1 text-[13px] font-medium"
                        style={at(300 + i * 250)}
                    >
                        {s}
                    </span>
                ))}
            </div>
        </Moment>
    );
}

export function ImportPicture() {
    return (
        <Moment
            className="grid w-full max-w-[310px] grid-cols-[auto_minmax(24px,1fr)_auto] items-center"
            label="Projects from Coolify, Vercel, Heroku and Railway move into launchroom with their apps, databases and domains."
        >
            <span className="flex flex-col gap-2">
                {['Coolify', 'Vercel', 'Heroku', 'Railway'].map((p) => (
                    <span
                        key={p}
                        className="rounded-control border border-border bg-card px-3 py-1.5 text-center text-[13px]"
                    >
                        {p}
                    </span>
                ))}
            </span>
            <span className="lr-grow-x block h-[1.5px] bg-foreground/35" style={at(300)} />
            <span className="flex flex-col gap-2 rounded-card border border-border bg-card p-3 shadow-card">
                <LogoMark className="size-5" />
                {['Apps', 'Databases', 'Domains'].map((p, i) => (
                    <span key={p} className="lr-in flex items-center gap-1.5 text-[13px]" style={at(700 + i * 250)}>
                        <Check className="size-3.5 text-status-ok" strokeWidth={2.5} />
                        {p}
                    </span>
                ))}
            </span>
        </Moment>
    );
}

export function OneFolderPicture() {
    return (
        <Moment
            className="w-full max-w-[290px] overflow-hidden rounded-card border border-border bg-card font-mono text-[12.5px] shadow-card"
            label="The launchroom folder holds compose.yml, the settings and the data. The command launchroom uninstall removes it."
        >
            <div className="flex flex-col gap-2 p-4">
                <span className="flex items-center gap-2 font-medium">
                    <Folder className="size-4" />
                    launchroom
                </span>
                {[
                    { icon: FileText, name: 'compose.yml' },
                    { icon: FileText, name: '.env' },
                    { icon: Folder, name: 'data' },
                ].map(({ icon: Icon, name }) => (
                    <span key={name} className="flex items-center gap-2 pl-6 text-muted-foreground">
                        <Icon className="size-3.5" />
                        {name}
                    </span>
                ))}
            </div>
            <div className="lr-in border-t border-border bg-recessed px-4 py-3" style={at(500)}>
                <span className="text-muted-foreground">$ </span>
                ./launchroom uninstall
            </div>
        </Moment>
    );
}

/*
 * Requests per day in millions, 28 November to 27 December 2026, on our
 * own launchroom. Read from the dashboard's Analytics page (234M
 * in total). The last day was not over yet.
 */
const requestsPerDay = [
    0.2, 0.4, 1.0, 2.2, 3.4, 8.2, 9.2, 8.5, 7.7, 9.0, 9.1, 10.3, 9.1, 8.9, 9.0, 8.9, 7.3, 7.9, 7.4, 7.0, 6.9, 8.0, 9.1,
    9.5, 10.3, 11.3, 13.3, 12.9, 12.6, 5.0,
];

const ticks: [number, string][] = [
    [0, '28 Nov'],
    [7, '5 Dec'],
    [14, '12 Dec'],
    [21, '19 Dec'],
    [28, '26 Dec'],
];

/**
 * Traffic of a launchroom in production: 30 days on one server. The bars are
 * one SVG, so every bar and gap has the same width at any size.
 */
export function ProductionTraffic({ className }: { className?: string }) {
    const max = 15;
    const h = 150;
    return (
        <Moment
            threshold={0.3}
            className={cn('rounded-sheet border border-border bg-card p-5 shadow-card sm:p-7', className)}
            label="Requests per day from 28 November to 27 December 2026: 7 to 13 million a day since 3 December, 234 million in total. The busiest day was 24 December with about 13 million."
        >
            <div className="flex items-baseline justify-between gap-4 text-[13px] text-muted-foreground">
                <span className="text-[14px] font-medium text-foreground">Requests per day</span>
                <span>Peak: 13M</span>
            </div>
            <div className="mt-6 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 text-[12px] text-muted-foreground tabular-nums">
                <div className="relative h-[200px] w-7">
                    {[0, 5, 10, 15].map((v) => (
                        <span
                            key={v}
                            className="absolute right-0 translate-y-1/2 leading-none"
                            style={{ bottom: `${(v / max) * 100}%` }}
                        >
                            {v === 0 ? '0' : `${v}M`}
                        </span>
                    ))}
                </div>
                <div className="relative h-[200px]">
                    {[0, 5, 10, 15].map((v) => (
                        <span
                            key={v}
                            className={cn('absolute inset-x-0 h-px', v === 0 ? 'bg-border-strong' : 'bg-border')}
                            style={{ bottom: `${(v / max) * 100}%` }}
                        />
                    ))}
                    <svg
                        viewBox={`0 0 300 ${h}`}
                        preserveAspectRatio="none"
                        className="absolute inset-0 size-full overflow-visible"
                    >
                        {requestsPerDay.map((r, i) => {
                            const x = i * 10 + 1.5;
                            const y = h - (r / max) * h;
                            const top = Math.min(1.5, h - y);
                            return (
                                <path
                                    key={i}
                                    d={`M${x} ${h}V${y + top}Q${x} ${y} ${x + 1.2} ${y}H${x + 5.8}Q${x + 7} ${y} ${x + 7} ${y + top}V${h}Z`}
                                    className="lr-bar fill-chart-1"
                                    fillOpacity={i === requestsPerDay.length - 1 ? 0.45 : 1}
                                    style={at(i * 18)}
                                />
                            );
                        })}
                    </svg>
                </div>
                <span />
                <div className="relative mt-2.5 h-4">
                    {ticks.map(([i, label]) => (
                        <span
                            key={label}
                            className="absolute -translate-x-1/2 leading-4 whitespace-nowrap"
                            style={{ left: `${((i + 0.5) / requestsPerDay.length) * 100}%` }}
                        >
                            {label}
                        </span>
                    ))}
                </div>
            </div>
            <p className="mt-4 text-[12px] text-muted-foreground">
                In early December, wrapped.vantezzen.io went viral on TikTok. Its analytics run on this server. The last
                day was not over yet.
            </p>
        </Moment>
    );
}
