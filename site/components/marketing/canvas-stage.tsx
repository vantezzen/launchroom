import { Boxes, Check, Clock, Database, Globe, MousePointer2, Plus, Server, Zap } from 'lucide-react';
import type { CSSProperties, ReactNode } from 'react';
import { Moment } from '@/components/marketing/moments';
import { cn } from '@/lib/cn';

/*
 * Introduces the canvas: acme-store arrives from Heroku with its database and
 * domain (docs: migrate/import-projects), then a Redis database is added
 * and connects itself. Plays once in view.
 */
const at = (ms: number) => ({ '--d': `${ms}ms` }) as CSSProperties;

const imported = [
    { icon: Globe, name: 'web', note: 'Next.js' },
    { icon: Database, name: 'postgres', note: '2.4 GB copied' },
    { icon: Zap, name: 'acme-store.com', note: 'Switch when ready' },
];
const kinds = [
    { icon: Globe, name: 'App' },
    { icon: Database, name: 'Database' },
    { icon: Boxes, name: 'Worker' },
    { icon: Clock, name: 'Cron job' },
];

function Service({
    icon,
    name,
    note,
    status,
    className,
    style,
}: {
    icon: ReactNode;
    name: string;
    note: string;
    status: string;
    className?: string;
    style: CSSProperties;
}) {
    return (
        <div className="absolute w-[46%] max-w-[230px] -translate-1/2" style={style}>
            <div className={cn('rounded-card border border-border bg-card p-3 shadow-card sm:p-4', className)}>
                <span className="flex items-center gap-2.5 sm:gap-3">
                    <span className="flex size-8 shrink-0 items-center justify-center rounded-[10px] border border-border sm:size-9">
                        {icon}
                    </span>
                    <span className="flex min-w-0 flex-col">
                        <span className="truncate text-[14px] leading-5 font-semibold">{name}</span>
                        <span className="truncate text-[12px] text-muted-foreground">{note}</span>
                    </span>
                </span>
                <span className="mt-2.5 flex items-center gap-1.5 text-[12px]">
                    <span className="size-2 rounded-full bg-status-ok" />
                    {status}
                </span>
            </div>
        </div>
    );
}

function Variable({ children, delay, style }: { children: string; delay: number; style: CSSProperties }) {
    return (
        <span className="absolute -translate-1/2" style={style}>
            <span
                className="lr-pop-in block rounded-full border border-border-strong bg-card px-2 py-0.5 font-mono text-[10px] text-muted-foreground sm:text-[11px]"
                style={at(delay)}
            >
                {children}
            </span>
        </span>
    );
}

export function CanvasStage({ className }: { className?: string }) {
    const line = (x2: number, delay: number) => (
        <svg
            viewBox="0 0 100 100"
            preserveAspectRatio="none"
            className="lr-reveal-down absolute inset-0 size-full"
            style={at(delay)}
        >
            <path
                d={`M50 24 C50 52 ${x2} 46 ${x2} 76`}
                fill="none"
                vectorEffect="non-scaling-stroke"
                strokeWidth={1.5}
                className="stroke-foreground/40"
            />
        </svg>
    );
    return (
        <Moment
            replay
            threshold={0.35}
            className={cn(
                'relative overflow-hidden rounded-sheet border border-border bg-background shadow-float',
                className,
            )}
            label="acme-store is imported from Heroku: the web app, the PostgreSQL database with 2.4 GB of data and the domain. They appear on the canvas, connected. Then a Redis database is added to the canvas and connects to the web app."
        >
            <div className="grid md:grid-cols-[270px_minmax(0,1fr)]">
                <div className="flex flex-col gap-6 border-b border-border bg-card p-5 md:border-r md:border-b-0 md:p-6">
                    <div>
                        <p className="flex items-center gap-2 text-[13px] font-semibold">
                            <Server className="size-4" />
                            Import from Heroku
                        </p>
                        <ul className="mt-3 flex flex-col gap-2.5">
                            {imported.map(({ icon: Icon, name, note }, i) => (
                                <li key={name} className="flex items-center gap-2.5 text-[13px]">
                                    <Icon className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="truncate font-medium">{name}</span>
                                        <span className="text-[12px] text-muted-foreground">{note}</span>
                                    </span>
                                    <span
                                        className="lr-pop-in flex size-[18px] items-center justify-center rounded-full bg-status-ok text-white dark:text-black"
                                        style={at(350 + i * 260)}
                                    >
                                        <Check className="size-3" strokeWidth={3} />
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div className="border-t border-border pt-5">
                        <p className="flex items-center gap-2 text-[13px] font-semibold">
                            <Plus className="size-4" />
                            Add to the canvas
                        </p>
                        <ul className="mt-3 grid grid-cols-4 gap-2 md:grid-cols-2">
                            {kinds.map(({ icon: Icon, name }) => (
                                <li
                                    key={name}
                                    className="flex flex-col items-center gap-1.5 rounded-control border border-border bg-background px-1 py-2.5 text-[12px] whitespace-nowrap"
                                >
                                    <Icon className="size-4" />
                                    {name}
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
                <div className="relative h-[330px] sm:h-[400px]">
                    <div className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px]" />
                    {line(74, 1350)}
                    {line(26, 3550)}
                    <Service
                        icon={<Globe className="size-[18px]" />}
                        name="web"
                        note="Next.js"
                        status="Live"
                        className="lr-in"
                        style={{ left: '50%', top: '22%', ...at(650) }}
                    />
                    <Service
                        icon={<Database className="size-[18px]" />}
                        name="postgres"
                        note="PostgreSQL 18"
                        status="Data copied"
                        className="lr-in"
                        style={{ left: '74%', top: '77%', ...at(1000) }}
                    />
                    <div className="lr-carry absolute inset-0">
                        <Service
                            icon={<Database className="size-[18px]" />}
                            name="redis"
                            note="Redis 7"
                            status="Running"
                            className="lr-carried"
                            style={{ left: '26%', top: '77%' }}
                        />
                        <MousePointer2 className="lr-carry-cursor absolute top-[80%] left-[30%] size-6 fill-foreground text-background opacity-0" />
                    </div>
                    <Variable delay={1700} style={{ left: '66%', top: '51%' }}>
                        DATABASE_URL
                    </Variable>
                    <Variable delay={3850} style={{ left: '34%', top: '51%' }}>
                        REDIS_URL
                    </Variable>
                </div>
            </div>
        </Moment>
    );
}
