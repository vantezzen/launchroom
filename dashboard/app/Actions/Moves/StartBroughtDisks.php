<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Data\Audit\AuditActor;
use App\Enums\Moves\ServerMoveStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\User;

/**
 * The disks a server move brings along ("Bring the disk along", docs/14
 * §13.8): each one gets its own move once everything that is copied runs on
 * the target.
 */
final readonly class StartBroughtDisks
{
    public function __construct(
        private OpenHandover $open,
    ) {}

    /**
     * @return bool whether all of them arrived
     */
    public function handle(ServerMove $move): bool
    {
        $arrived = true;

        foreach ($move->options->bring as $id) {
            $storage = Storage::query()->where('team_id', $move->team_id)->where('public_id', $id)->first();

            if (! $storage instanceof Storage || $storage->owner_server_id !== $move->source_server_id) {
                continue;
            }

            $arrived = false;
            $child = $move->children()->where('storage_id', $storage->id)->latest('id')->first();

            // One someone cancelled is left alone: the disk stays, and so does the server.
            if ($child instanceof ServerMove) {
                if ($child->status === ServerMoveStatus::Cancelled) {
                    $this->say($move, "{$storage->name} stays on {$move->source->name}. Move it on its page, or cancel this move.");
                }

                continue;
            }

            try {
                $this->open->handle($storage, Server::query()->whereKey($move->target_server_id)->firstOrFail(), $move->backupFirst(), false, $move->created_by === null ? null : User::query()->find($move->created_by), AuditActor::system(), $move);
                $this->say($move, null);
            } catch (DomainRuleViolation $e) {
                $this->say($move, "{$storage->name} can’t move yet: {$e->getMessage()}");
            }
        }

        return $arrived;
    }

    private function say(ServerMove $move, ?string $message): void
    {
        if ($move->error !== $message) {
            $move->forceFill(['error' => $message])->save();
        }
    }
}
