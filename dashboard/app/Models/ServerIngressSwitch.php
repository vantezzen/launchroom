<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Contracts\HasTransitionTable;
use App\Enums\Servers\ServerIngressMode;
use App\Enums\Servers\SideBySidePlatform;
use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasStatusTransitions;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A server installed beside another platform's proxy (D141, docs/05 §4.2):
 * its edge listens on loopback while `standby`, the owner stops the old
 * proxy in the old platform and switches; Switch back returns to standby.
 * launchroom never stops, scales or reconfigures the other proxy.
 *
 * @property int $id
 * @property int $team_id
 * @property int $server_id
 * @property ServerIngressMode $status
 * @property SideBySidePlatform|null $platform
 * @property string|null $last_error why the last switch didn't hold (product words)
 * @property Carbon|null $switch_started_at
 * @property Carbon|null $switched_at
 * @property Carbon|null $switched_back_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 */
#[Fillable(['team_id', 'server_id', 'platform'])]
final class ServerIngressSwitch extends Model
{
    use BelongsToTeam;

    /** @use HasStatusTransitions<ServerIngressMode> */
    use HasStatusTransitions;

    /** How long Switch back is offered after a switch (the page then hides the card). */
    public const int SWITCH_BACK_DAYS = 7;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'standby',
    ];

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * The dashboard's own server still runs beside another proxy (standby or
     * switching): its address isn't served by launchroom yet, so it is
     * reached through an SSH tunnel on localhost (D141).
     */
    public static function controlPlaneBesideProxy(): bool
    {
        return self::query()
            ->where('status', '!=', ServerIngressMode::Public->value)
            ->whereIn('server_id', Server::query()->controlPlane()->select('id'))
            ->exists();
    }

    /** The edge listens on loopback only (rendered into system.caddy.ingress). */
    public function standby(): bool
    {
        return $this->status === ServerIngressMode::Standby;
    }

    /** Still shown on the server page: not switched, or switched recently. */
    public function visible(CarbonInterface $now): bool
    {
        return $this->status !== ServerIngressMode::Public
            || $this->switched_at === null
            || $this->switched_at->greaterThan($now->copy()->subDays(self::SWITCH_BACK_DAYS));
    }

    /**
     * @param  ServerIngressMode  $from
     * @param  ServerIngressMode  $to
     */
    protected function recordTransition(HasTransitionTable $from, HasTransitionTable $to, ?string $note): void
    {
        $this->last_error = $to === ServerIngressMode::Standby ? $note : null;

        match (true) {
            $to === ServerIngressMode::Switching => $this->forceFill(['switch_started_at' => now()]),
            $to === ServerIngressMode::Public => $this->forceFill(['switched_at' => now()]),
            $from === ServerIngressMode::Public => $this->forceFill(['switched_back_at' => now()]),
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ServerIngressMode::class,
            'platform' => SideBySidePlatform::class,
            'switch_started_at' => 'datetime',
            'switched_at' => 'datetime',
            'switched_back_at' => 'datetime',
        ];
    }
}
