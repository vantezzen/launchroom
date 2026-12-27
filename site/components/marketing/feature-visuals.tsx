import {
    Archive,
    ArrowRight,
    Check,
    Database,
    FileCode2,
    Globe,
    HeartPulse,
    House,
    Lock,
    PackageCheck,
    RotateCcw,
    Router,
    Users,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { Device } from '@/components/marketing/device';
import { Moment } from '@/components/marketing/moments';
import { at, dots, stage } from '@/components/marketing/story';
import { cn } from '@/lib/cn';

/*
 * Pictures of the /features pages, in the style of the landing page's story
 * (story.tsx): the markup is the end state, the shared `.lr-*` classes play it
 * once in view. Every claim in them is in the user docs.
 */

const card = 'rounded-card border border-border bg-card shadow-card';
const box = 'flex size-9 shrink-0 items-center justify-center rounded-[10px] border border-border [&_svg]:size-[18px]';

function Tick({ delay, className }: { delay?: number; className?: string }) {
    return (
        <span
            className={cn(
                'flex size-[18px] shrink-0 items-center justify-center rounded-full bg-status-ok text-white dark:text-black',
                delay !== undefined && 'lr-pop-in',
                className,
            )}
            style={delay !== undefined ? at(delay) : undefined}
        >
            <Check className="size-3" strokeWidth={3} />
        </span>
    );
}

/** Small cards stacked in a StorageCard's picture: an icon, a name, a value. */
export function Rows({ rows }: { rows: { icon: ReactNode; name: string; note?: string; value?: ReactNode }[] }) {
    return (
        <span className="flex w-full max-w-[400px] flex-col gap-2.5">
            {rows.map((r) => (
                <span key={r.name} className={cn(card, 'flex items-center gap-3 px-3.5 py-2.5')}>
                    <span className="[&_svg]:size-4">{r.icon}</span>
                    <span className="flex min-w-0 flex-1 flex-col">
                        <span className="truncate text-[13.5px] leading-5 font-medium">{r.name}</span>
                        {r.note ? <span className="truncate text-[12px] text-muted-foreground">{r.note}</span> : null}
                    </span>
                    {r.value ? <span className="shrink-0 text-[12px] text-muted-foreground">{r.value}</span> : null}
                </span>
            ))}
        </span>
    );
}

/** A wrong DELETE, the second before it, and the orders back in a new database. */
export function PointInTimeStage({ className }: { className?: string }) {
    const minutes = ['14:30', '14:31', '14:32', '14:33', '14:34'];
    const database = (name: string, children: ReactNode, cls?: string, delay?: number) => (
        <div
            className={cn(card, 'flex items-center gap-3 p-4 sm:p-5', cls)}
            style={delay !== undefined ? at(delay) : undefined}
        >
            <span className={box}>
                <Database />
            </span>
            <span className="min-w-0 flex-1 truncate text-[15px] font-semibold">{name}</span>
            <span className="relative shrink-0 text-[14px] font-medium tabular-nums">{children}</span>
        </div>
    );
    return (
        <Moment
            replay
            threshold={0.4}
            className={cn(stage, className)}
            label="At 14:32:07 someone deletes all orders in the PostgreSQL database. A restore to 14:32:06 brings a second database with all 12,480 orders next to it."
        >
            <div className={dots} />
            <div className="relative flex flex-col gap-8 p-5 sm:gap-10 sm:p-10">
                <div className="grid gap-4 md:grid-cols-2 md:gap-6">
                    {database(
                        'orders-db',
                        <>
                            <span className="lr-swap-out absolute right-0 whitespace-nowrap opacity-0" style={at(900)}>
                                12,480 orders
                            </span>
                            <span className="lr-swap-in whitespace-nowrap text-status-error" style={at(950)}>
                                0 orders
                            </span>
                        </>,
                    )}
                    {database(
                        'orders-db-restored',
                        <span className="whitespace-nowrap text-status-ok">12,480 orders</span>,
                        'lr-in border-status-ok',
                        2900,
                    )}
                </div>
                <div className={cn(card, 'px-4 pt-5 pb-4 sm:px-8 sm:pt-6')}>
                    <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 text-[13px]">
                        <span
                            className="lr-in rounded-[8px] bg-status-error-soft px-2.5 py-1 font-mono text-[12px] text-status-error"
                            style={at(700)}
                        >
                            14:32:07 DELETE FROM orders
                        </span>
                        <span className="lr-in flex items-center gap-1.5 font-medium" style={at(2200)}>
                            <RotateCcw className="size-3.5" />
                            Restore to 14:32:06
                        </span>
                    </div>
                    <div className="relative mt-9 h-px bg-border-strong">
                        <span className="absolute inset-y-0 left-0 w-1/2">
                            <span className="lr-grow-x absolute -top-px h-[3px] w-full bg-status-ok" style={at(100)} />
                        </span>
                        <span className="absolute top-1/2 left-[53%] -translate-1/2">
                            <span
                                className="lr-pop-in flex size-5 items-center justify-center rounded-full bg-status-error text-white dark:text-black"
                                style={at(700)}
                            >
                                <X className="size-3" strokeWidth={3} />
                            </span>
                        </span>
                        <span className="lr-seek absolute inset-0">
                            <span className="absolute top-1/2 left-1/2 h-9 w-[3px] -translate-1/2 rounded-full bg-foreground" />
                        </span>
                    </div>
                    <div className="mt-6 flex justify-between font-mono text-[11px] text-muted-foreground">
                        {minutes.map((m) => (
                            <span key={m}>{m}</span>
                        ))}
                    </div>
                </div>
            </div>
        </Moment>
    );
}

/** Four weeks of backups, each week with a test restore, in the user's own storage. */
export function BackupStage({ className }: { className?: string }) {
    return (
        <Moment
            replay
            threshold={0.4}
            className={cn(stage, className)}
            label="Four weeks of daily database backups. Every week, launchroom restores the newest one as a test. The backups are encrypted and stored with the provider you choose."
        >
            <div className={dots} />
            <div className="relative grid items-center gap-5 p-5 sm:p-10 lg:grid-cols-[minmax(0,7fr)_minmax(50px,1.5fr)_minmax(0,3.5fr)] lg:gap-0">
                <div className={cn(card, 'p-5 sm:p-6')}>
                    <span className="flex items-center gap-3">
                        <span className={box}>
                            <Database />
                        </span>
                        <span className="flex flex-col">
                            <span className="text-[15px] font-semibold">postgres</span>
                            <span className="text-[13px] text-muted-foreground">Backed up every day</span>
                        </span>
                    </span>
                    <span className="mt-5 flex flex-col gap-2.5">
                        {[0, 1, 2, 3].map((week) => (
                            <span key={week} className="flex items-center gap-1.5 sm:gap-2">
                                {[0, 1, 2, 3, 4, 5, 6].map((day) => (
                                    <span
                                        key={day}
                                        className="lr-pop-in flex size-6 items-center justify-center rounded-[6px] bg-status-ok-soft text-status-ok sm:size-7"
                                        style={at(150 + (week * 7 + day) * 45)}
                                    >
                                        <Check className="size-3.5" strokeWidth={2.5} />
                                    </span>
                                ))}
                                <span
                                    className="lr-in ml-auto flex items-center gap-1.5 text-[12px] font-medium sm:text-[13px]"
                                    style={at(420 + week * 315)}
                                >
                                    <Tick />
                                    <span className="max-sm:hidden">Test restore passed</span>
                                    <span className="sm:hidden">Tested</span>
                                </span>
                            </span>
                        ))}
                    </span>
                </div>
                <span className="hidden lg:block">
                    <span className="lr-grow-x block h-[1.5px] w-full bg-foreground/35" style={at(1500)} />
                </span>
                <div className={cn(card, 'lr-in flex flex-col items-center px-5 py-7 text-center')} style={at(1750)}>
                    <Archive className="size-8" strokeWidth={1.5} />
                    <span className="mt-3 text-[15px] font-semibold">Your backup storage</span>
                    <span className="mt-1 flex items-center gap-1.5 text-[13px] text-muted-foreground">
                        <Lock className="size-3.5" />
                        Encrypted before upload
                    </span>
                </div>
            </div>
        </Moment>
    );
}

/** A vulnerable package replaced during the build, without a commit (docs: security/security-updates). */
export function PatchStage({ className }: { className?: string }) {
    const steps = [
        'Known flaw found in acme-store',
        'App rebuilt with the fixed version',
        'Health check passed',
        'Live',
    ];
    return (
        <Moment
            replay
            threshold={0.4}
            className={cn(stage, className)}
            label="lodash 4.17.21 in the shop has a known flaw. launchroom rebuilds the app with lodash 4.18.0, checks its health and puts it live. The repository isn't changed."
        >
            <div className={dots} />
            <div className="relative grid items-stretch gap-4 p-5 sm:p-10 lg:grid-cols-2 lg:gap-6">
                <div className={cn(card, 'flex flex-col justify-between gap-6 p-5 sm:p-7')}>
                    <span className="flex items-center gap-3">
                        <span className={box}>
                            <PackageCheck />
                        </span>
                        <span className="text-[17px] font-semibold">lodash</span>
                        <span className="relative ml-auto text-[13px] font-medium">
                            <span
                                className="lr-swap-out absolute right-0 whitespace-nowrap text-status-error opacity-0"
                                style={at(2200)}
                            >
                                Known flaw
                            </span>
                            <span className="lr-swap-in whitespace-nowrap text-status-ok" style={at(2300)}>
                                Fixed automatically
                            </span>
                        </span>
                    </span>
                    <span className="flex items-center gap-4 font-mono text-[22px] font-medium tracking-[-0.02em] sm:text-[28px]">
                        <span className="text-muted-foreground line-through decoration-status-error/60">4.17.21</span>
                        <ArrowRight className="size-5 text-muted-foreground" />
                        <span className="lr-in" style={at(1000)}>
                            4.18.0
                        </span>
                    </span>
                    <span className="text-[13px] text-muted-foreground">
                        No commit and no pull request in your repository
                    </span>
                </div>
                <ul className={cn(card, 'flex flex-col justify-center gap-4 p-5 text-[14px] sm:p-7')}>
                    {steps.map((s, i) => (
                        <li key={s} className="lr-in flex items-center gap-3" style={at(300 + i * 550)}>
                            <Tick />
                            {s}
                        </li>
                    ))}
                </ul>
            </div>
        </Moment>
    );
}
