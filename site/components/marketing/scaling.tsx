'use client';
import { Pause, Play, Users } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Device, type DeviceRender } from '@/components/marketing/device';
import { cn } from '@/lib/cn';

/*
 * The scaling picture on the landing page: one server grows into a setup with
 * its own build, app and edge servers. It plays once in view, then the
 * scrubber moves between the levels. The server-rendered markup is the last
 * level, so it stays complete without JavaScript or with reduced motion.
 * Every level is a setup from the docs (roles-and-placement, storage,
 * high-availability-ingress): a database keeps one replica, a Mac or home
 * machine never takes public traffic.
 */
const levels = [
    { name: 'One server', text: 'The app, its database and the builds share one VPS.' },
    { name: 'Build server', text: 'A computer at home joins and takes over the builds. It needs no open ports.' },
    { name: 'App servers', text: 'Two more servers run copies of the shop, and requests are shared between them.' },
    { name: 'Block storage', text: 'The database outgrows its disk and moves to attached block storage.' },
    { name: 'Edge servers', text: 'Two servers only take traffic. If one goes down, DNS sends visitors to the other.' },
    {
        name: 'More app servers',
        text: 'Two more servers join, and launchroom spreads the copies of the shop over all four.',
    },
];
const last = levels.length - 1;

type Item = {
    id: string;
    render: DeviceRender;
    x: number;
    y: number;
    /** First level it appears on. */
    from: number;
    /** What it does, from the given level on. */
    roles: [number, string][];
};

const items: Item[] = [
    {
        id: 'main-1',
        render: 'server',
        x: 50,
        y: 55,
        from: 0,
        roles: [
            [0, 'App, database, builds'],
            [1, 'App, database'],
            [2, 'Traffic, database'],
            [4, 'Database, dashboard'],
        ],
    },
    { id: 'home-pc', render: 'tower', x: 31, y: 86, from: 1, roles: [[1, 'Builds']] },
    { id: 'app-1', render: 'server', x: 31, y: 55, from: 2, roles: [[2, 'Runs the shop']] },
    { id: 'app-2', render: 'server', x: 69, y: 55, from: 2, roles: [[2, 'Runs the shop']] },
    { id: 'storage', render: 'disk', x: 69, y: 86, from: 3, roles: [[3, 'Database files']] },
    { id: 'edge-1', render: 'server', x: 31, y: 24, from: 4, roles: [[4, 'Takes traffic']] },
    { id: 'edge-2', render: 'server', x: 69, y: 24, from: 4, roles: [[4, 'Takes traffic']] },
    { id: 'app-3', render: 'server', x: 11.5, y: 55, from: 5, roles: [[5, 'Runs the shop']] },
    { id: 'app-4', render: 'server', x: 88.5, y: 55, from: 5, roles: [[5, 'Runs the shop']] },
];

type Line = { a: [number, number]; b: [number, number]; from: number; to?: number; kind: 'public' | 'private' };
const visitors: [number, number] = [50, 5];
const spot = (id: string): [number, number] => {
    const item = items.find((i) => i.id === id)!;
    return [item.x, item.y];
};
const link = (a: string, b: string, from: number): Line => ({ a: spot(a), b: spot(b), from, kind: 'private' });
const lines: Line[] = [
    { a: visitors, b: spot('main-1'), from: 0, to: 3, kind: 'public' },
    link('main-1', 'home-pc', 1),
    link('app-1', 'main-1', 2),
    link('app-2', 'main-1', 2),
    link('main-1', 'storage', 3),
    link('app-3', 'main-1', 5),
    link('app-4', 'main-1', 5),
    { a: visitors, b: spot('edge-1'), from: 4, kind: 'public' },
    { a: visitors, b: spot('edge-2'), from: 4, kind: 'public' },
    ...['edge-1', 'edge-2'].flatMap((e) => [link(e, 'app-1', 4), link(e, 'app-2', 4)]),
    ...['edge-1', 'edge-2'].flatMap((e) => [link(e, 'app-3', 5), link(e, 'app-4', 5)]),
];

export function ScalingStage({ className }: { className?: string }) {
    const ref = useRef<HTMLDivElement>(null);
    const [level, setLevel] = useState(last);
    const [playing, setPlaying] = useState(false);

    useEffect(() => {
        const el = ref.current;
        if (!el || !('IntersectionObserver' in window)) return;
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        let armed = false;
        const io = new IntersectionObserver(
            ([entry]) => {
                if (!armed) {
                    armed = true;
                    setLevel(0);
                }
                if (entry.isIntersecting) {
                    setPlaying(true);
                    io.disconnect();
                }
            },
            { threshold: 0.45 },
        );
        io.observe(el);
        return () => io.disconnect();
    }, []);

    useEffect(() => {
        if (!playing) return;
        const t = setTimeout(() => {
            if (level >= last) setPlaying(false);
            else setLevel(level + 1);
        }, 2400);
        return () => clearTimeout(t);
    }, [playing, level]);

    const go = (to: number) => {
        setPlaying(false);
        setLevel(to);
    };
    const toggle = () => {
        if (!playing && level >= last) setLevel(0);
        setPlaying(!playing);
    };
    // While it plays, the bar runs towards the next level at constant speed: it shows time.
    const progress = (Math.min(level + (playing ? 1 : 0), last) / last) * 100;
    const run = playing && level < last ? 'duration-[2400ms] ease-linear' : 'duration-300 ease-[var(--lr-out)]';
    const servers = items.filter((i) => i.from <= level && i.render !== 'disk').length;

    return (
        <div
            ref={ref}
            className={cn('overflow-hidden rounded-sheet border border-border bg-background shadow-float', className)}
        >
            <div
                role="img"
                aria-label={`${levels[level].name}: ${levels[level].text}`}
                className="relative h-[430px] sm:h-[620px]"
            >
                <div className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px] opacity-60" />
                <svg
                    aria-hidden="true"
                    viewBox="0 0 100 100"
                    preserveAspectRatio="none"
                    className="absolute inset-0 size-full"
                >
                    {lines.map((l, i) => (
                        <line
                            key={i}
                            x1={l.a[0]}
                            y1={l.a[1]}
                            x2={l.b[0]}
                            y2={l.b[1]}
                            vectorEffect="non-scaling-stroke"
                            strokeWidth={1.5}
                            strokeDasharray={l.kind === 'private' ? '5 4' : undefined}
                            className={cn(
                                'transition-opacity duration-300 ease-out',
                                level >= l.from && level <= (l.to ?? last) && 'delay-200',
                                l.kind === 'private' ? 'stroke-signal' : 'stroke-foreground/50',
                                level >= l.from && level <= (l.to ?? last) ? 'opacity-100' : 'opacity-0',
                            )}
                        />
                    ))}
                </svg>
                <span
                    aria-hidden="true"
                    className="absolute top-[5%] left-1/2 flex -translate-1/2 items-center gap-1.5 rounded-full border border-border-strong bg-card px-3 py-1 text-[12px] font-medium sm:text-[13px]"
                >
                    <Users className="size-3.5" />
                    Visitors
                </span>
                {items.map((item) => {
                    const on = level >= item.from;
                    const role = item.roles.findLast(([from]) => level >= from)?.[1] ?? item.roles[0][1];
                    return (
                        <div
                            key={item.id}
                            aria-hidden="true"
                            className={cn(
                                'absolute w-[18%] -translate-1/2 transition-[opacity,scale,translate] duration-500 ease-[var(--lr-out)] sm:w-[16.5%]',
                                on ? 'opacity-100' : 'scale-95 opacity-0',
                                item.id === 'main-1' && 'duration-700 ease-[var(--lr-in-out)]',
                                item.id === 'main-1' && level === 0 && 'scale-[2.1] sm:scale-[2]',
                            )}
                            style={{ left: `${item.x}%`, top: `${item.y}%` }}
                        >
                            <div className="flex flex-col items-center overflow-hidden rounded-[10px] border border-border bg-card px-1 pb-1.5 text-center shadow-card sm:rounded-card sm:px-2 sm:pb-3">
                                <Device
                                    render={item.render}
                                    width={170}
                                    fluid
                                    sizes="(min-width: 640px) 290px, 110px"
                                    className={item.render === 'tower' ? 'mt-1' : '-mt-1 sm:-mt-5'}
                                />
                                <span className="font-mono text-[9.5px] leading-4 font-medium whitespace-nowrap sm:text-[13px] sm:leading-5">
                                    {item.id}
                                </span>
                                <span className="hidden text-[12px] leading-4 whitespace-nowrap text-muted-foreground sm:block">
                                    {role}
                                </span>
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className="border-t border-border bg-card px-4 pt-4 pb-5 sm:px-8 sm:pt-6 sm:pb-7">
                <div className="flex min-h-24 items-start justify-between gap-6 sm:min-h-12">
                    <p className="text-[15px] leading-6 text-muted-foreground">
                        <span className="font-semibold text-foreground">{levels[level].name}.</span>{' '}
                        {levels[level].text}
                    </p>
                    <p className="shrink-0 text-[13px] leading-6 text-muted-foreground tabular-nums">
                        {servers} {servers === 1 ? 'server' : 'servers'}
                    </p>
                </div>
                <div className="mt-3 flex items-start gap-4 sm:gap-6">
                    <button
                        type="button"
                        onClick={toggle}
                        aria-label={playing ? 'Pause' : 'Play'}
                        className="flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-full bg-foreground text-background transition-[opacity,scale] duration-150 hover:opacity-85 active:scale-[0.97]"
                    >
                        {playing ? (
                            <Pause className="size-4 fill-current" />
                        ) : (
                            <Play className="ml-0.5 size-4 fill-current" />
                        )}
                    </button>
                    <div className="relative mt-[17px] flex-1 px-2 sm:px-10">
                        <div className="relative h-1.5 rounded-full bg-border-strong">
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'absolute inset-0 origin-left rounded-full bg-foreground transition-transform',
                                    run,
                                )}
                                style={{ transform: `scaleX(${progress / 100})` }}
                            />
                            <input
                                type="range"
                                min={0}
                                max={last}
                                step={1}
                                value={level}
                                onChange={(e) => go(Number(e.target.value))}
                                aria-label="Size of the setup"
                                aria-valuetext={`${levels[level].name}, ${servers} ${servers === 1 ? 'server' : 'servers'}`}
                                className="peer absolute -inset-x-2.5 -top-4 z-10 m-0 h-9 w-[calc(100%+20px)] cursor-pointer opacity-0"
                            />
                            {levels.map((l, i) => (
                                <span
                                    key={l.name}
                                    aria-hidden="true"
                                    className={cn(
                                        'absolute top-1/2 size-3 -translate-1/2 rounded-full border-2 border-card transition-colors duration-300',
                                        i <= level ? 'bg-foreground' : 'bg-border-strong',
                                    )}
                                    style={{ left: `${(i / last) * 100}%` }}
                                />
                            ))}
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'group/thumb pointer-events-none absolute inset-0 transition-transform peer-focus-visible:[&>span]:ring-2 peer-focus-visible:[&>span]:ring-signal',
                                    run,
                                )}
                                style={{ transform: `translateX(${progress}%)` }}
                            >
                                <span className="absolute top-1/2 left-0 size-5 -translate-1/2 rounded-full border-[5px] border-foreground bg-card shadow-card" />
                            </span>
                        </div>
                        <div aria-hidden="true" className="relative mt-4 hidden h-5 md:block">
                            {levels.map((l, i) => (
                                <span
                                    key={l.name}
                                    onClick={() => go(i)}
                                    className={cn(
                                        'absolute -translate-x-1/2 cursor-pointer text-[13px] whitespace-nowrap transition-colors duration-150 hover:text-foreground',
                                        i === level ? 'font-medium text-foreground' : 'text-muted-foreground',
                                    )}
                                    style={{ left: `${(i / last) * 100}%` }}
                                >
                                    {l.name}
                                </span>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
