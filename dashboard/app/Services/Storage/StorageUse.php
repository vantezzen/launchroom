<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\VolumeAccess;
use App\Enums\Storage\VolumeCopyStatus;
use App\Enums\VolumeRetirementStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\RestoreRun;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageMove;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use Illuminate\Contracts\Database\Eloquent\Builder;

/** What still needs a storage (D170): nothing with data on it is let go. */
final readonly class StorageUse
{
    /**
     * @param  Server|null  $on  only what this server keeps there
     *
     * @throws DomainRuleViolation naming what is in the way
     */
    public function assertUnused(Storage $storage, string $verb, ?Server $on = null): void
    {
        $services = array_values(Volume::query()->where('storage_id', $storage->id)->when($on instanceof Server, static fn ($query) => $query->where(static fn (\Illuminate\Contracts\Database\Query\Builder $kept) => $kept->where('server_id', $on?->id)
            // Of data for several servers, only what runs there needs it.
            ->orWhere(static fn (\Illuminate\Contracts\Database\Query\Builder $several) => $several->where('access', VolumeAccess::SeveralServers->value)->whereIn('service_instance_id', Placement::query()->select('service_instance_id')->where('server_id', $on?->id)))))->with('serviceInstance.service')->get()
            ->map(static fn (Volume $volume): string => $volume->serviceInstance->service->name)->unique()->all());

        // Nothing can be deleted on a server that was replaced or revoked.
        $there = static fn (Builder $server): Builder => $server->whereIn('id', Server::query()->notRevoked()->when($on instanceof Server, static fn ($query) => $query->whereKey($on?->id))->select('id'));

        $reason = match (true) {
            $services !== [] => 'It holds the data of '.$this->list($services).'. Move '.(count($services) === 1 ? 'it' : 'them').' to another storage first.',
            StorageAddressChange::query()->where('storage_id', $storage->id)->whereIn('status', StorageAddressChangeStatus::nonTerminal())->exists() => 'It is getting another address right now.',
            StorageMove::query()->where('to_storage_id', $storage->id)->whereIn('status', StorageMoveStatus::open())->exists() => 'Data is moving to it right now.',
            RestoreRun::query()->where('storage_choice', $storage->public_id)->whereIn('status', RestoreRunStatus::nonTerminal())->exists() => 'A backup is being restored to it right now.',
            ServerMoveItem::query()->whereHas('move', static fn (Builder $move): Builder => $move->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::underway())))->whereIn('status', MoveItemStatus::arriving())->whereJsonContains('places', [['to' => $storage->public_id]])->exists() => 'A server move brings data to it.',
            ($refused = $this->refused($storage, $there)) !== null => $refused,
            VolumeCopy::query()->where('storage_id', $storage->id)->pending()->whereHas('server', $there)->exists() => 'It still has old copies. Delete them first.',
            VolumeRetirement::query()->where('storage_id', $storage->id)->pending()->whereHas('server', $there)->exists() => 'It still has the data of a deleted service. That is removed when its retention ends.',
            default => null,
        };

        if ($reason !== null) {
            $what = $on instanceof Server ? "{$on->name} from {$storage->name}" : $storage->name;

            throw DomainRuleViolation::conflict("You can’t {$verb} {$what} yet. {$reason}");
        }
    }

    /**
     * Data a server was told to delete and refused to: no retention ends that.
     *
     * @param  \Closure(Builder): Builder  $there
     */
    private function refused(Storage $storage, \Closure $there): ?string
    {
        $stuck = VolumeRetirement::query()->where('storage_id', $storage->id)->where('status', VolumeRetirementStatus::Requested->value)->whereNotNull('message')->whereHas('server', $there)->with('server')->orderBy('id')->first()
            ?? VolumeCopy::query()->where('storage_id', $storage->id)->where('status', VolumeCopyStatus::Requested->value)->whereNotNull('message')->whereHas('server', $there)->with('server')->orderBy('id')->first();

        return $stuck === null ? null : "{$stuck->server->name} couldn’t delete {$stuck->docker_name} ({$stuck->label}): {$stuck->message}";
    }

    /**
     * @param  list<string>  $names
     */
    private function list(array $names): string
    {
        $shown = array_slice($names, 0, 3);
        $more = count($names) - count($shown);

        if ($more > 0) {
            return implode(', ', $shown)." and {$more} more";
        }

        $last = array_pop($shown);

        return $shown === [] ? (string) $last : implode(', ', $shown)." and {$last}";
    }
}
