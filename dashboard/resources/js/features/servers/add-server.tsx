import { ArrowUpRight, Check, Copy, Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import { DeviceImage } from '@/components/devices/device-image';
import type { DeviceKind } from '@/components/devices/device-image';
import { ChoiceTiles } from '@/components/patterns/choice-tiles';
import { useDocsUrl } from '@/components/patterns/learn-more';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';
import { RoleCard } from '@/features/servers/server-roles';
import { maskCommand } from '@/features/servers/mask-command';
import { roleNeeds, roleTitles } from '@/features/servers/server-status';

export const ADD_SERVER_STEPS = [
    { id: 'machine', title: 'What is it' },
    { id: 'roles', title: 'What it does' },
    { id: 'connect', title: 'Connect' },
];

/** The page description of every Add server step (one line, D116). */
export const ADD_SERVER_DESCRIPTION =
    'Any Linux machine or Mac. The command installs what it needs.';

export type Machine =
    | 'cloud'
    | 'dedicated'
    | 'home'
    | 'mac'
    | 'board'
    | 'entry';

const MACHINES: {
    value: Machine;
    label: string;
    description: string;
    device: DeviceKind;
    roles: App.Enums.ServerRole[];
    /** One line under "What should it do?" for this machine. */
    hint: string;
    /** Roles it can't take, with the reason (D53). */
    limits?: Partial<Record<App.Enums.ServerRole, string>>;
}[] = [
    {
        value: 'cloud',
        label: 'Cloud server',
        description: 'A VPS from any provider',
        device: 'cloud',
        roles: ['runtime', 'edge'],
        hint: 'Suggested for a cloud server: it has a public address, so it can run your apps and serve them. You can change this any time.',
    },
    {
        value: 'dedicated',
        label: 'Dedicated server',
        description: 'Bare metal, rented',
        device: 'dedicated',
        roles: ['runtime', 'edge'],
        hint: 'Suggested for a dedicated server: it has a public address and room for many apps. You can change this any time.',
    },
    {
        value: 'home',
        label: 'Machine at home',
        description: 'Desktop, mini PC, NAS',
        device: 'minipc',
        roles: ['build'],
        hint: 'A home machine makes a fast build server. It connects out, so it works behind your router.',
    },
    {
        value: 'mac',
        label: 'Mac',
        description: 'Mac mini, MacBook, iMac',
        device: 'compact',
        roles: ['build'],
        hint: 'A Mac makes a fast build server, also for your x86 servers. With OrbStack or Colima it can run apps too.',
        limits: {
            edge: 'Docker on a Mac runs in a Linux VM, so it can’t receive public traffic. Use a public server for that.',
        },
    },
    {
        value: 'board',
        label: 'Small board',
        description: 'Raspberry Pi and similar',
        device: 'sbc',
        roles: ['runtime'],
        hint: 'Good for small apps and databases. It connects out, so it works behind your router.',
    },
    {
        value: 'entry',
        label: 'Public server in front',
        description: 'A small VPS for servers at home',
        device: 'cloud',
        roles: ['edge'],
        hint: 'It takes the traffic for your servers at home and passes it on over the private network. It runs no apps and no builds.',
        limits: {
            runtime:
                'A public server in front only serves traffic. Your apps keep running at home.',
            build: 'A public server in front only serves traffic. Builds stay on your other servers.',
        },
    },
];

export function machine(value: string | null | undefined) {
    return MACHINES.find((m) => m.value === value) ?? null;
}

export function MachineTiles({
    value,
    onChange,
}: {
    value: Machine | null;
    onChange: (value: Machine) => void;
}) {
    return (
        <ChoiceTiles
            label="What kind of machine is it?"
            columns={3}
            value={value}
            onChange={onChange}
            options={MACHINES.map((m) => ({
                value: m.value,
                label: m.label,
                description: m.description,
                media: <DeviceImage device={m.device} size={120} />,
            }))}
        />
    );
}

/**
 * The way out for someone without a server yet (D116): a quiet row under
 * the machine tiles that opens the docs page on renting one.
 */
export function NeedAServer() {
    const docs = useDocsUrl();

    return (
        <a
            href={docs('getting-started/get-a-server')}
            target="_blank"
            rel="noreferrer"
            className="group flex items-center gap-3 rounded-xl border border-dashed px-4 py-3 transition-colors duration-fast hover:border-border-strong hover:bg-hover focus-visible:ring-2 focus-visible:ring-signal focus-visible:outline-none"
        >
            <DeviceImage device="cloud" size={64} />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="type-label">Don’t have a server yet?</span>
                <span className="type-small text-muted-foreground">
                    Rent one from any provider in a few minutes. 2 CPUs and 4 GB
                    of memory are plenty to start.
                </span>
            </span>
            <span className="flex shrink-0 items-center gap-0.5 type-small text-signal">
                <span className="hidden sm:inline">How to get one</span>
                <ArrowUpRight className="size-3.5" aria-hidden="true" />
                <span className="sr-only">(opens in a new tab)</span>
            </span>
        </a>
    );
}

const ROLE_ORDER: App.Enums.ServerRole[] = ['runtime', 'edge', 'build'];

export function RolePicker({
    value,
    onChange,
    limits = {},
}: {
    value: App.Enums.ServerRole[];
    onChange: (roles: App.Enums.ServerRole[]) => void;
    /** Roles the machine can't take, with the reason (D53). */
    limits?: Partial<Record<App.Enums.ServerRole, string>>;
}) {
    return (
        <div
            role="group"
            aria-label="What should it do?"
            className="grid gap-4 sm:grid-cols-3"
        >
            {ROLE_ORDER.map((role) => {
                const on = value.includes(role);
                const limit = limits[role];

                if (limit) {
                    return (
                        <RoleCard
                            key={role}
                            role={role}
                            on={false}
                            disabled
                            note={limit}
                            aria-label={roleTitles[role]}
                        />
                    );
                }

                return (
                    <RoleCard
                        key={role}
                        role={role}
                        on={on}
                        disabled={false}
                        needs={roleNeeds[role]}
                        aria-label={roleTitles[role]}
                        onToggle={() =>
                            onChange(
                                ROLE_ORDER.filter((r) =>
                                    r === role ? !on : value.includes(r),
                                ),
                            )
                        }
                    />
                );
            })}
        </div>
    );
}

/** The roles in the words of the role cards, for the step summary. */
export function roleSummary(roles: App.Enums.ServerRole[]): string {
    return ROLE_ORDER.filter((role) => roles.includes(role))
        .map((role) => roleTitles[role])
        .join(', ');
}

/**
 * One install command on the inverse block (flows §10 step 3): the join
 * token masked until revealed, Copy takes the full command.
 */
export function InstallCommand({ command }: { command: string }) {
    const [revealed, setRevealed] = useState(false);
    const [copied, copy] = useClipboard();
    const shown = revealed ? command : maskCommand(command);
    const done = copied === command;

    return (
        <div className="flex flex-col gap-3 rounded-xl bg-foreground px-4 py-3.5 text-background sm:flex-row sm:items-start">
            <div className="flex min-w-0 flex-1 gap-3">
                <span
                    aria-hidden="true"
                    className="type-mono opacity-50 select-none"
                >
                    $
                </span>
                <code className="min-w-0 flex-1 type-mono break-all">
                    {shown}
                </code>
            </div>
            <div className="flex shrink-0 items-center justify-end gap-1.5">
                <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    className="text-background hover:bg-background/10 hover:text-background"
                    aria-label={
                        revealed ? 'Hide the join token' : 'Show the join token'
                    }
                    aria-pressed={revealed}
                    onClick={() => setRevealed((value) => !value)}
                >
                    {revealed ? (
                        <EyeOff aria-hidden="true" />
                    ) : (
                        <Eye aria-hidden="true" />
                    )}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    onClick={() => void copy(command)}
                >
                    {done ? (
                        <Check aria-hidden="true" />
                    ) : (
                        <Copy aria-hidden="true" />
                    )}
                    {done ? 'Copied' : 'Copy'}
                </Button>
            </div>
        </div>
    );
}
