import { Check, Database, GitCommitHorizontal, Globe, LoaderCircle } from 'lucide-react';
import type { CSSProperties, ReactNode } from 'react';
import { Device, type DeviceRender, type DeviceState } from '@/components/marketing/device';
import { Moment } from '@/components/marketing/moments';
import { cn } from '@/lib/cn';

/*
 * One project on top, the servers it runs on below (servers page). Each part
 * of the project is paired with a server of its own. The cards and devices
 * always show; only the lines and results animate (`.lr-in`, `.lr-grow-*` in
 * app/global.css, delayed with --d).
 */
const at = (ms: number) => ({ '--d': `${ms}ms` }) as CSSProperties;

function StageCard({
    icon,
    title,
    subtitle,
    result,
    delay,
}: {
    icon: ReactNode;
    title: string;
    subtitle: string;
    result: ReactNode;
    delay: number;
}) {
    return (
        <div className="flex min-w-0 flex-1 flex-col gap-3 rounded-card border border-border bg-card p-4 shadow-card">
            <div className="flex items-center gap-3">
                <span className="flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border">
                    {icon}
                </span>
                <span className="flex min-w-0 flex-col text-left">
                    <span className="truncate text-[14px] leading-5 font-semibold">{title}</span>
                    <span className="truncate type-small text-muted-foreground">{subtitle}</span>
                </span>
            </div>
            <span className="lr-in flex items-center gap-1.5 text-[13px]" style={at(delay)}>
                {result}
            </span>
        </div>
    );
}

function StageServer({
    render,
    state,
    name,
    where,
    role,
}: {
    render: DeviceRender;
    state?: DeviceState;
    name: string;
    where: string;
    role: string;
}) {
    return (
        <div className="flex w-[112px] shrink-0 flex-col items-center gap-2 text-center sm:w-auto">
            <Device render={render} state={state} width={230} fluid sizes="230px" />
            <span className="flex flex-col">
                <span className="font-mono text-[12px] leading-5 font-medium sm:text-[13px]">{name}</span>
                <span className="type-small text-muted-foreground">{where}</span>
            </span>
            <span className="rounded-full border border-border bg-card px-2.5 py-0.5 type-small whitespace-nowrap">
                {role}
            </span>
        </div>
    );
}

function Down({ delay }: { delay: number }) {
    return (
        <span className="hidden h-10 justify-center sm:flex">
            <span
                className="lr-grow-y block h-full border-l-[1.5px] border-dashed border-border-strong"
                style={at(delay)}
            />
        </span>
    );
}

const ok = <span className="size-2 shrink-0 rounded-full bg-status-ok" />;

export function PlatformStage({ className }: { className?: string }) {
    const columns = [
        {
            card: (
                <StageCard
                    icon={<GitCommitHorizontal className="size-[18px]" />}
                    title="git push"
                    subtitle="Gift cards at checkout"
                    delay={300}
                    result={
                        <>
                            <LoaderCircle className="size-3.5 text-status-progress motion-safe:animate-spin" />
                            Building
                        </>
                    }
                />
            ),
            server: <StageServer render="tower" state="busy" name="home-tower" where="At home" role="Builds" />,
        },
        {
            card: (
                <StageCard
                    icon={<Globe className="size-[18px]" />}
                    title="web"
                    subtitle="acme-store.com"
                    delay={1200}
                    result={
                        <>
                            {ok}
                            Live with HTTPS
                        </>
                    }
                />
            ),
            server: <StageServer render="server" name="vps-1" where="Rented server" role="Serves visitors" />,
        },
        {
            card: (
                <StageCard
                    icon={<Database className="size-[18px]" />}
                    title="postgres"
                    subtitle="PostgreSQL 18"
                    delay={2000}
                    result={
                        <>
                            <Check className="size-3.5 text-status-ok" strokeWidth={2.5} />
                            Backup tested
                        </>
                    }
                />
            ),
            server: <StageServer render="server" name="vps-2" where="Rented server" role="Runs the database" />,
        },
    ];
    return (
        <Moment
            threshold={0.15}
            className={cn(
                'relative overflow-hidden rounded-sheet border border-border bg-background shadow-float',
                className,
            )}
            label="One project across three servers. A git push is built on a computer at home, the web app runs on a rented server with HTTPS, and its PostgreSQL database runs on a second rented server with a tested backup. A private network connects the three."
        >
            <div className="absolute inset-0 [background-image:radial-gradient(var(--border-strong)_1px,transparent_1px)] [background-size:20px_20px] opacity-60" />
            <div className="relative hidden px-10 pt-10 pb-10 sm:block">
                <div className="grid grid-cols-3">
                    {columns.map((c, i) => (
                        <div key={i} className="flex items-center">
                            <span
                                className={cn('h-[1.5px] w-5 lg:w-8', i > 0 && 'lr-grow-x bg-foreground/35')}
                                style={at(i * 850)}
                            />
                            {c.card}
                            <span
                                className={cn('h-[1.5px] w-5 lg:w-8', i < 2 && 'lr-grow-x bg-foreground/35')}
                                style={at(600 + i * 850)}
                            />
                        </div>
                    ))}
                </div>
                <div className="grid grid-cols-3">
                    {columns.map((_, i) => (
                        <Down key={i} delay={200 + i * 850} />
                    ))}
                </div>
                <div className="relative grid grid-cols-3">
                    <span className="absolute top-[72px] right-[16.6%] left-[16.6%] border-t-[1.5px] border-dashed border-signal lg:top-[92px]" />
                    {columns.map((c, i) => (
                        <div key={i} className="relative flex justify-center px-4">
                            {c.server}
                        </div>
                    ))}
                </div>
                <p className="mt-6 text-center font-mono text-[12px] text-signal">
                    private network, set up by launchroom
                </p>
            </div>
            <div className="relative flex flex-col gap-4 p-4 sm:hidden">
                {columns.map((c, i) => (
                    <div key={i} className="flex items-center gap-3">
                        {c.card}
                        {c.server}
                    </div>
                ))}
                <p className="text-center font-mono text-[11px] text-signal">private network, set up by launchroom</p>
            </div>
        </Moment>
    );
}
