<?php

declare(strict_types=1);

namespace App\Actions\Security;

use App\Events\NodeStateInvalidated;
use App\Models\Domain;
use App\Models\Security\BotCheckKey;
use App\Models\Team;
use App\Services\Security\BotCheckKeys;
use Illuminate\Support\Facades\DB;

/**
 * The one writer of bot check keys (D158): every team with a domain that
 * has bot protection gets one AES-256 key, shared by all its edges so a
 * pass works on each of them. A key older than 30 days is retired for a new
 * one; the retired key is still sent as `previousKey` for 7 days (the
 * pass's lifetime) and then deleted. A team without bot protection retires
 * its key. Runs from the scheduler (`launchroom:bot-check:keys`) and for one
 * team when a domain turns bot protection on
 * (App\Actions\Domains\UpdateDomainRouting), so the first render already
 * has a key. Renders only read; the edges of a team whose keys changed
 * re-render.
 */
final readonly class ProvisionBotCheckKeys
{
    public const int ROTATE_AFTER_DAYS = 30;

    public function __construct(
        private BotCheckKeys $keys,
    ) {}

    /**
     * Every team that has keys or bot protection, or only $teamId.
     *
     * @return list<int> ids of the teams whose keys changed
     */
    public function handle(?int $teamId = null): array
    {
        $teams = Domain::query()->whereNotNull('bot_check')->distinct()->pluck('team_id')
            ->merge(BotCheckKey::query()->distinct()->pluck('team_id'))
            ->filter(static fn (mixed $id): bool => is_int($id) && ($teamId === null || $id === $teamId))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $changed = [];

        foreach ($teams as $team) {
            if ($this->ensure($team)) {
                $changed[] = $team;
                NodeStateInvalidated::edges($team);
            }
        }

        return $changed;
    }

    /**
     * @return bool whether the team's keys changed (what its edges are sent)
     */
    private function ensure(int $teamId): bool
    {
        return DB::transaction(function () use ($teamId): bool {
            // One provisioner per team at a time (scheduler and a domain change can overlap).
            if (! Team::query()->whereKey($teamId)->lockForUpdate()->exists()) {
                return false;
            }

            $before = $this->sent($teamId);
            BotCheckKey::query()->where('team_id', $teamId)->where('retired_at', '<=', now()->subDays(BotCheckKeys::PREVIOUS_DAYS))->delete();
            $current = $this->keys->current($teamId);
            $used = Domain::query()->where('team_id', $teamId)->whereNotNull('bot_check')->exists();

            if (! $used) {
                BotCheckKey::query()->where('team_id', $teamId)->whereNull('retired_at')->update(['retired_at' => now()]);
            } elseif (! $current instanceof BotCheckKey || $current->created_at->lessThanOrEqualTo(now()->subDays(self::ROTATE_AFTER_DAYS))) {
                BotCheckKey::query()->where('team_id', $teamId)->whereNull('retired_at')->update(['retired_at' => now()]);
                $this->keys->create($teamId, random_bytes(32));
            }

            return $before !== $this->sent($teamId);
        });
    }

    /**
     * The team's current key and newest retired one: what its edges are
     * sent (the retired one while it is younger than 7 days).
     */
    private function sent(int $teamId): string
    {
        $retired = BotCheckKey::query()->where('team_id', $teamId)->whereNotNull('retired_at')->latest('retired_at')->value('id');

        return ($this->keys->current($teamId)->id ?? '').'|'.(is_int($retired) ? $retired : '');
    }
}
