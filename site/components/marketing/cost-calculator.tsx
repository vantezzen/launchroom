'use client';
import { Minus, Plus } from 'lucide-react';
import { useId, useState } from 'react';
import { cn } from '@/lib/cn';
import {
    backupNote,
    formatPrice,
    memoryNeeded,
    notEstimated,
    platformEstimates,
    pricesReadOnLabel,
    serverOptions,
    sizes,
    type Inputs,
    type Size,
} from '@/lib/pricing';

function Stepper({
    label,
    hint,
    value,
    min,
    max,
    onChange,
}: {
    label: string;
    hint?: string;
    value: number;
    min: number;
    max: number;
    onChange: (n: number) => void;
}) {
    const id = useId();
    const button =
        'inline-flex size-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-hover hover:text-foreground disabled:opacity-40 disabled:hover:bg-transparent';
    return (
        <div className="flex items-center justify-between gap-4 py-3">
            <div className="min-w-0">
                <p id={id} className="text-sm font-medium">
                    {label}
                </p>
                {hint ? <p className="type-small text-muted-foreground">{hint}</p> : null}
            </div>
            <div
                role="group"
                aria-labelledby={id}
                className="flex shrink-0 items-center gap-1 rounded-control border border-border-strong bg-card p-0.5"
            >
                <button
                    type="button"
                    className={button}
                    onClick={() => onChange(Math.max(min, value - 1))}
                    disabled={value <= min}
                    aria-label={`Fewer: ${label}`}
                >
                    <Minus className="size-3.5" aria-hidden="true" />
                </button>
                <output aria-live="polite" className="w-7 text-center font-mono text-sm tabular-nums">
                    {value}
                </output>
                <button
                    type="button"
                    className={button}
                    onClick={() => onChange(Math.min(max, value + 1))}
                    disabled={value >= max}
                    aria-label={`More: ${label}`}
                >
                    <Plus className="size-3.5" aria-hidden="true" />
                </button>
            </div>
        </div>
    );
}

function SizePicker({ value, onChange }: { value: Size; onChange: (s: Size) => void }) {
    return (
        <fieldset className="flex items-center justify-between gap-4 py-3">
            <legend className="sr-only">Memory per app and worker</legend>
            <div aria-hidden="true">
                <p className="text-sm font-medium">Memory per app and worker</p>
            </div>
            <div className="flex shrink-0 gap-0.5 rounded-control border border-border-strong bg-recessed p-0.5">
                {sizes.map((s) => (
                    <label
                        key={s.value}
                        className={cn(
                            'cursor-pointer rounded-md px-2.5 py-1.5 text-[13px] transition-colors has-focus-visible:outline-2 has-focus-visible:outline-foreground',
                            value === s.value
                                ? 'bg-card font-medium text-foreground shadow-card'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <input
                            type="radio"
                            name="size"
                            value={s.value}
                            checked={value === s.value}
                            onChange={() => onChange(s.value)}
                            className="sr-only"
                        />
                        {s.label}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

export function CostCalculator() {
    const [inputs, setInputs] = useState<Inputs>({ apps: 2, workers: 1, size: 0.5, postgres: 1, redis: 1, members: 1 });
    const set = (patch: Partial<Inputs>) => setInputs((i) => ({ ...i, ...patch }));

    const estimates = platformEstimates(inputs).sort((a, b) => a.total - b.total);
    const servers = serverOptions(inputs);
    const need = memoryNeeded(inputs);

    return (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
            <div className="rounded-card border border-border bg-card p-5 shadow-card">
                <p className="type-label text-muted-foreground">What you run</p>
                <div className="mt-2 divide-y divide-border">
                    <Stepper label="Web apps" value={inputs.apps} min={0} max={20} onChange={(apps) => set({ apps })} />
                    <Stepper
                        label="Background workers"
                        hint="Queues, schedulers"
                        value={inputs.workers}
                        min={0}
                        max={20}
                        onChange={(workers) => set({ workers })}
                    />
                    <SizePicker value={inputs.size} onChange={(size) => set({ size })} />
                    <Stepper
                        label="Databases"
                        hint="PostgreSQL or MySQL"
                        value={inputs.postgres}
                        min={0}
                        max={10}
                        onChange={(postgres) => set({ postgres })}
                    />
                    <Stepper label="Redis" value={inputs.redis} min={0} max={10} onChange={(redis) => set({ redis })} />
                    <Stepper
                        label="Team members"
                        value={inputs.members}
                        min={1}
                        max={20}
                        onChange={(members) => set({ members })}
                    />
                </div>
            </div>

            <div className="flex flex-col gap-4">
                <div className="rounded-card border border-border-strong bg-card p-5 shadow-card">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <p className="type-label text-muted-foreground">On your own server with launchroom</p>
                        <p className="type-small text-muted-foreground">{need} GB of memory</p>
                    </div>
                    {servers.length > 0 ? (
                        <ul className="mt-3 grid gap-2 sm:grid-cols-2">
                            {servers.map(({ provider, plan }) => (
                                <li
                                    key={provider.id}
                                    className="flex items-center justify-between gap-3 rounded-[10px] border border-border bg-recessed px-3 py-2.5"
                                >
                                    <span className="min-w-0">
                                        <span className="block text-sm font-medium">{provider.name}</span>
                                        <span className="block type-small text-muted-foreground">{plan.name}</span>
                                    </span>
                                    <span className="font-mono text-lg font-medium tabular-nums">
                                        {formatPrice(plan.price, plan.currency)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="mt-3 text-sm text-muted-foreground">
                            This needs more than 32 GB of memory. Split it across two servers, or pick a dedicated
                            server.
                        </p>
                    )}
                    <p className="mt-3 type-small text-muted-foreground">
                        launchroom is free. One server runs the dashboard, the builds and everything above.{' '}
                        {backupNote.text}
                    </p>
                </div>

                <div className="rounded-card border border-border bg-card p-5 shadow-card">
                    <p className="type-label text-muted-foreground">The same on a hosting platform</p>
                    <ul className="mt-3 divide-y divide-border">
                        {estimates.map((e) => (
                            <li key={e.id} className="flex items-start justify-between gap-4 py-3">
                                <span className="min-w-0">
                                    <a
                                        href={e.source}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {e.name}
                                    </a>
                                    <span className="block type-small text-muted-foreground">{e.basis}</span>
                                </span>
                                <span className="shrink-0 font-mono text-lg font-medium tabular-nums">
                                    {formatPrice(e.total)}
                                </span>
                            </li>
                        ))}
                        {notEstimated.map((n) => (
                            <li key={n.name} className="flex items-start justify-between gap-4 py-3">
                                <span className="min-w-0">
                                    <a
                                        href={n.source}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {n.name}
                                    </a>
                                    <span className="block type-small text-muted-foreground">{n.text}</span>
                                </span>
                                <span className="shrink-0 type-small text-muted-foreground">By usage</span>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-2 type-small text-muted-foreground">
                        Per month, without VAT, bandwidth or storage. Prices from each vendor’s page on{' '}
                        {pricesReadOnLabel}.
                    </p>
                </div>
            </div>
        </div>
    );
}
