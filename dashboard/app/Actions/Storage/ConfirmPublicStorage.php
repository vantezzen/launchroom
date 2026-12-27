<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Storage\NetworkAddressInput;
use App\Enums\AuditAction;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageProblem;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageStatus;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Services\Storage\NetworkStorages;
use Illuminate\Support\Facades\DB;

/**
 * A person says that a network storage may have a public address (D170,
 * docs/09 §6.7), and what waited for that goes on. It counts for the
 * storage, so another server or another public address asks nothing new.
 */
final readonly class ConfirmPublicStorage
{
    public function __construct(
        private RetryStorageSetup $retry,
        private ConnectStorageServer $connect,
        private ChangeStorageAddress $change,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Storage $storage, User $user, AuditActor $actor): Storage
    {
        return DB::transaction(function () use ($storage, $user, $actor): Storage {
            $storage = Storage::query()->whereKey($storage->id)->with(['servers.server', 'addressChange'])->lockForUpdate()->firstOrFail();
            $public = StorageSetupRefusal::Public->value;
            $joining = $storage->servers->filter(static fn (StorageServer $row): bool => ! $row->connected && $row->connect_failure === $public);
            $change = $storage->addressChange?->status === StorageAddressChangeStatus::Failed && $storage->addressChange->failure === $public ? $storage->addressChange : null;
            $row = $joining->first() ?? $storage->servers->first(static fn (StorageServer $seen): bool => $seen->problem === StorageProblem::PublicAddress);
            $failed = $storage->status === StorageStatus::Failed && $storage->failure === $public;

            if (! $failed && ! $row instanceof StorageServer && ! $change instanceof StorageAddressChange) {
                throw DomainRuleViolation::conflict("{$storage->name} doesn’t wait for a confirmation.");
            }

            $row ??= $storage->servers->first();
            $storage->forceFill(['public_confirmed_at' => now(), 'public_confirmed_by' => $user->id])->save();
            $this->audit->handle(new AuditEntryData(AuditAction::StoragePublicConfirmed, $actor, $storage->team_id, 'storage', $storage->public_id, [
                'name' => $storage->name,
                'host' => $change->host ?? $storage->host,
                'address' => $change->found_address ?? $row?->address,
                'server' => $row?->server->public_id,
                'firewall' => $row instanceof StorageServer && ! NetworkStorages::firewallOff($row->server),
            ]));

            if ($failed) {
                $storage = $this->retry->handle($storage, $user);
            }

            foreach ($joining as $waiting) {
                $this->connect->handle($storage, $waiting->server, null, $user, $actor);
            }

            if ($change instanceof StorageAddressChange) {
                $this->change->handle($storage, new NetworkAddressInput($change->host, $change->export_path, $change->port, $change->nfs_version), $user, $actor);
            }

            NodeStateInvalidated::servers($storage->servers->pluck('server_id')->all());

            return $storage;
        });
    }
}
