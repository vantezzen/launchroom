import { useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    AbilityFields,
    lifetimeEnd,
    lifetimeLabel,
    startingAbilities,
} from '@/features/api-tokens/ability-fields';

type Ability = App.Enums.ApiAbility;
type TeamOption = App.Data.Api.ApiTeamOptionData;

/** What a person decides when they let the CLI or an AI app in. */
export function useSignInForm(
    teams: TeamOption[],
    suggested: Ability[],
    defaultLifetime: number,
) {
    const initial = teams.find((team) => team.current) ?? teams[0];

    return useForm({
        team: initial?.id ?? '',
        abilities: startingAbilities(initial, suggested),
        fullAccess: false,
        expiresInDays: defaultLifetime,
    });
}

/**
 * Team, lifetime and access of a sign-in (docs/16 §4, §7.7). What was asked
 * for beyond the Deploy preset is mentioned and never preselected.
 */
export function SignInChoices({
    form,
    teams,
    lifetimes,
    suggested,
    asker,
    requested,
    requestedFullAccess = false,
}: {
    form: ReturnType<typeof useSignInForm>;
    teams: TeamOption[];
    lifetimes: number[];
    suggested: Ability[];
    /** Who asked, starting a sentence ("The CLI"). */
    asker: string;
    requested: Ability[];
    requestedFullAccess?: boolean;
}) {
    const team = teams.find((entry) => entry.id === form.data.team);
    const asked = [
        ...(requestedFullAccess ? ['Full access'] : []),
        ...requested.map(
            (ability) =>
                team?.abilities.find((option) => option.value === ability)
                    ?.label ?? ability,
        ),
    ];

    return (
        <>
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
                            onValueChange={(value) =>
                                form.setData({
                                    ...form.data,
                                    team: value,
                                    abilities: startingAbilities(
                                        teams.find(
                                            (entry) => entry.id === value,
                                        ),
                                        suggested,
                                    ),
                                })
                            }
                        >
                            <SelectTrigger id="team" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {teams.map((entry) => (
                                    <SelectItem key={entry.id} value={entry.id}>
                                        {entry.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.team} />
                    </div>
                )}

                <div className="grid gap-2">
                    <Label htmlFor="lifetime">Stays signed in for</Label>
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
                                <SelectItem key={days} value={String(days)}>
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
                    {asker} also asked for {asked.join(', ')}. Choose it below
                    only if you need it.
                </p>
            )}

            <AbilityFields
                key={form.data.team}
                legend="Access"
                idPrefix="sign-in-ability"
                team={team}
                value={form.data.abilities}
                onChange={(abilities) => form.setData('abilities', abilities)}
                fullAccess={form.data.fullAccess}
                onFullAccessChange={(fullAccess) =>
                    form.setData('fullAccess', fullAccess)
                }
            >
                <InputError message={form.errors.abilities} />
            </AbilityFields>
        </>
    );
}
