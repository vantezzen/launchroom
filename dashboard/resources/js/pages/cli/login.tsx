import { Head, router, useForm } from '@inertiajs/react';
import {
    CircleCheck,
    CircleX,
    Clock,
    Laptop,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { MetaDivider } from '@/components/patterns/meta-line';
import { TimeAgo } from '@/components/time-ago';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import {
    AbilityFields,
    startingAbilities,
    lifetimeEnd,
    lifetimeLabel,
} from '@/features/api-tokens/ability-fields';
import { AuthFrame } from '@/features/auth/auth-frame';
import { approve, deny, enter } from '@/routes/cli-login';
import { noLayout } from '@/lib/pages';

type Props = {
    login: App.Data.Api.CliLoginRequestData | null;
    teamOptions: App.Data.Api.ApiTeamOptionData[];
    lifetimes: number[];
    defaultLifetime: number;
    suggestedAbilities: App.Enums.ApiAbility[];
    /** Asked for by the CLI, never preselected. */
    requestedAbilities: App.Enums.ApiAbility[];
    requestedFullAccess: boolean;
};

function Outcome({
    icon,
    title,
    children,
}: {
    icon: ReactNode;
    title: string;
    children: ReactNode;
}) {
    return (
        <>
            <Head title="CLI sign-in" />
            <AuthFrame
                title={title}
                description={children}
                media={
                    <span className="flex size-12 items-center justify-center rounded-xl bg-recessed">
                        {icon}
                    </span>
                }
            >
                <span />
            </AuthFrame>
        </>
    );
}

/**
 * "Sign in to the launchroom CLI?" (docs/16 §4): the person types the code
 * their terminal shows (a code that came with a link proves nothing), then
 * approves into one of their teams with the abilities and lifetime they
 * pick. Calm, one decision, no layout chrome.
 */
export default function CliLogin({
    login,
    teamOptions: teams,
    lifetimes,
    defaultLifetime,
    suggestedAbilities,
    requestedAbilities,
    requestedFullAccess,
}: Props) {
    if (login === null) {
        return <EnterCode />;
    }

    if (login.status === 'approved' || login.status === 'consumed') {
        return (
            <Outcome
                title="You're signed in"
                icon={
                    <CircleCheck
                        className="size-6 text-status-ok"
                        aria-hidden="true"
                    />
                }
            >
                Go back to your terminal. You can revoke this sign-in any time
                in Settings → Tokens & CLI.
            </Outcome>
        );
    }

    if (login.status === 'denied') {
        return (
            <Outcome
                title="Sign-in denied"
                icon={
                    <CircleX
                        className="size-6 text-muted-foreground"
                        aria-hidden="true"
                    />
                }
            >
                Nothing was granted, and the terminal has stopped waiting.
            </Outcome>
        );
    }

    if (login.expired) {
        return (
            <Outcome
                title="This code expired"
                icon={
                    <Clock
                        className="size-6 text-muted-foreground"
                        aria-hidden="true"
                    />
                }
            >
                Run launchroom login again for a new one.
            </Outcome>
        );
    }

    return (
        <Approve
            login={login}
            teams={teams}
            lifetimes={lifetimes}
            defaultLifetime={defaultLifetime}
            suggested={suggestedAbilities}
            requested={requestedAbilities}
            requestedFullAccess={requestedFullAccess}
        />
    );
}

/**
 * The code is always typed, never taken from the link: only the terminal
 * that started the sign-in shows it.
 */
function EnterCode() {
    // What `launchroom login` asked for rides along as a hint.
    const query =
        typeof window === 'undefined'
            ? new URLSearchParams()
            : new URLSearchParams(window.location.search);
    const form = useForm({
        code: '',
        access: query.get('access') ?? '',
        abilities: query.get('abilities') ?? '',
    });

    return (
        <>
            <Head title="CLI sign-in" />
            <AuthFrame
                title="Sign in to the launchroom CLI"
                description="Type the code your terminal shows. Only continue if you ran launchroom login yourself."
            >
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(enter().url);
                    }}
                    className="flex flex-col gap-4"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="code">Code</Label>
                        <Input
                            id="code"
                            name="code"
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                            placeholder="WDJB-MJHT"
                            autoComplete="off"
                            autoCapitalize="characters"
                            className="text-center type-mono tracking-[0.2em] uppercase"
                            autoFocus
                        />
                        <InputError message={form.errors.code} />
                    </div>
                    <Button type="submit" disabled={form.processing}>
                        Continue
                    </Button>
                </form>
            </AuthFrame>
        </>
    );
}

function Approve({
    login,
    teams,
    lifetimes,
    defaultLifetime,
    suggested,
    requested,
    requestedFullAccess,
}: {
    login: App.Data.Api.CliLoginRequestData;
    teams: App.Data.Api.ApiTeamOptionData[];
    lifetimes: number[];
    defaultLifetime: number;
    suggested: App.Enums.ApiAbility[];
    requested: App.Enums.ApiAbility[];
    /** `launchroom login --full-access`, only mentioned. */
    requestedFullAccess: boolean;
}) {
    const initial = teams.find((team) => team.current) ?? teams[0];

    const form = useForm({
        team: initial?.id ?? '',
        abilities: startingAbilities(initial, suggested),
        fullAccess: false,
        expiresInDays: defaultLifetime,
    });
    const [denying, setDenying] = useState(false);
    const team = teams.find((entry) => entry.id === form.data.team);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(approve(login.userCode).url);
    };

    const machine = login.hostname ?? 'Unknown machine';
    const requestedLabels = requested.map(
        (ability) =>
            team?.abilities.find((option) => option.value === ability)?.label ??
            ability,
    );
    const asked = [
        ...(requestedFullAccess ? ['Full access'] : []),
        ...requestedLabels,
    ];

    return (
        <>
            <Head title="CLI sign-in" />
            <AuthFrame
                title="Sign in to the launchroom CLI?"
                description="A launchroom CLI asked for a token for your account. Approve only if you started it yourself."
                className="max-w-[440px]"
                footer={
                    <>
                        Requested <TimeAgo value={login.createdAt} />
                        {login.ip && <> from {login.ip}</>}
                    </>
                }
            >
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <div className="flex flex-col items-center gap-4 rounded-xl border bg-card px-5 py-5 shadow-card">
                        <p
                            className="type-mono text-[28px] leading-none tracking-[0.18em]"
                            aria-label={`Code ${login.userCode.split('').join(' ')}`}
                        >
                            {login.userCode}
                        </p>
                        <div className="flex items-center gap-2 type-small text-muted-foreground">
                            <Laptop className="size-4" aria-hidden="true" />
                            <span>{machine}</span>
                            <MetaDivider />
                            <span>
                                {login.clientName}
                                {login.version && ` ${login.version}`}
                            </span>
                        </div>
                        <p className="type-small text-muted-foreground">
                            Machine and client name are what that computer
                            reported. launchroom can't check them.
                        </p>
                    </div>

                    {login.fromAnotherAddress && (
                        <div
                            role="alert"
                            className="flex items-start gap-3 rounded-lg border px-4 py-3 type-small"
                        >
                            <TriangleAlert
                                className="mt-0.5 size-4 shrink-0 text-status-progress"
                                aria-hidden="true"
                            />
                            <span>
                                This request came from{' '}
                                <span className="type-mono">{login.ip}</span>,
                                not from the address you're using now. If
                                someone sent you this code, deny it.
                            </span>
                        </div>
                    )}

                    <div
                        className={
                            teams.length > 1
                                ? 'grid items-start gap-4 sm:grid-cols-2'
                                : 'grid gap-4'
                        }
                    >
                        {teams.length > 1 && (
                            <div className="grid gap-2">
                                <Label htmlFor="team">Team</Label>
                                <Select
                                    value={form.data.team}
                                    onValueChange={(value) => {
                                        const next = teams.find(
                                            (entry) => entry.id === value,
                                        );
                                        form.setData({
                                            ...form.data,
                                            team: value,
                                            abilities: startingAbilities(
                                                next,
                                                suggested,
                                            ),
                                        });
                                    }}
                                >
                                    <SelectTrigger id="team" className="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {teams.map((entry) => (
                                            <SelectItem
                                                key={entry.id}
                                                value={entry.id}
                                            >
                                                {entry.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={form.errors.team} />
                            </div>
                        )}

                        <div className="grid gap-2">
                            <Label htmlFor="lifetime">
                                Stays signed in for
                            </Label>
                            <Select
                                value={String(form.data.expiresInDays)}
                                onValueChange={(value) =>
                                    form.setData('expiresInDays', Number(value))
                                }
                            >
                                <SelectTrigger id="lifetime" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {lifetimes.map((days) => (
                                        <SelectItem
                                            key={days}
                                            value={String(days)}
                                        >
                                            {lifetimeLabel(days)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <p className="type-small text-muted-foreground">
                                {lifetimeEnd(form.data.expiresInDays)}
                            </p>
                        </div>
                    </div>

                    {asked.length > 0 && (
                        <p className="type-small text-muted-foreground">
                            The CLI also asked for {asked.join(', ')}. Choose it
                            below only if you need it.
                        </p>
                    )}

                    <AbilityFields
                        key={form.data.team}
                        legend="Access"
                        idPrefix="cli-ability"
                        team={team}
                        value={form.data.abilities}
                        onChange={(abilities) =>
                            form.setData('abilities', abilities)
                        }
                        fullAccess={form.data.fullAccess}
                        onFullAccessChange={(fullAccess) =>
                            form.setData('fullAccess', fullAccess)
                        }
                    >
                        <InputError message={form.errors.abilities} />
                    </AbilityFields>

                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={form.processing || denying}
                            onClick={() => {
                                setDenying(true);
                                router.post(
                                    deny(login.userCode).url,
                                    {},
                                    { onFinish: () => setDenying(false) },
                                );
                            }}
                        >
                            Deny
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && !denying && <Spinner />}
                            Approve
                        </Button>
                    </div>
                </form>
            </AuthFrame>
        </>
    );
}

CliLogin.layout = noLayout;
