<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\Data\Api\ApiAbilityOptionData;
use App\Data\Api\ApiTeamOptionData;
use App\Data\Api\ApiTokenData;
use App\Enums\ApiAbility;
use App\Enums\ApiTokenClient;
use App\Enums\TeamRole;
use App\Models\ApiToken;
use App\Models\Team;
use App\Models\User;

/**
 * What the token pages offer (docs/16 §1.3, §4): the user's teams with the
 * abilities their role there can use, and the user's own tokens.
 */
final class ApiTokenOptions
{
    /**
     * Token lifetimes offered (days, config/api.php).
     *
     * @return list<int>
     */
    public static function lifetimes(): array
    {
        $lifetimes = [];

        foreach ((array) config('api.token_lifetimes') as $days) {
            if (is_int($days)) {
                $lifetimes[] = $days;
            }
        }

        return $lifetimes;
    }

    public static function defaultLifetime(): int
    {
        $days = config()->integer('api.default_token_days');
        $lifetimes = self::lifetimes();

        return in_array($days, $lifetimes, true) ? $days : $lifetimes[0];
    }

    /**
     * @param  ApiTokenClient  $for  whose token it will be: some abilities aren't offered to apps and robots
     * @return list<ApiTeamOptionData>
     */
    public function teams(User $user, ApiTokenClient $for = ApiTokenClient::Dashboard): array
    {
        $teams = $user->teams()->orderBy('name')->get();
        $options = [];

        foreach ($teams as $team) {
            $role = $user->roleIn($team);

            if (! $role instanceof TeamRole) {
                continue;
            }

            $options[] = new ApiTeamOptionData(
                id: $team->public_id,
                name: $team->name,
                role: $role,
                current: $team->id === $user->current_team_id,
                abilities: self::abilities($user, $team, $for),
            );
        }

        return $options;
    }

    /**
     * @return list<ApiAbilityOptionData>
     */
    public static function abilities(User $user, Team $team, ApiTokenClient $for): array
    {
        return array_map(static fn (ApiAbility $ability): ApiAbilityOptionData => new ApiAbilityOptionData(
            value: $ability,
            label: $ability->label(),
            description: $ability->description(),
            available: $user->mayHoldAbility($team, $ability),
            default: in_array($ability, ApiAbility::defaults(), true),
            locked: $ability->alwaysGranted(),
            chosenByName: $ability->chosenByName(),
        ), array_values(array_filter(ApiAbility::cases(), static fn (ApiAbility $ability): bool => $ability->heldBy($for))));
    }

    /**
     * @return list<ApiTokenData>
     */
    public function tokens(User $user): array
    {
        return array_values(ApiToken::query()
            ->ownedBy($user)
            ->whereIn('team_id', Team::query()->select('id')->whereIn('id', $user->teamIdsQuery()))
            ->with('team:id,public_id,name')
            ->orderByDesc('id')
            ->get()
            ->map(ApiTokenData::fromToken(...))
            ->all());
    }
}
