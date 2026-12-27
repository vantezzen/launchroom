<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Backups\VolumeConsistency;
use App\Enums\Storage\VolumeAccess;
use App\Events\CanvasChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Volumes\VolumeAccessRules;
use Illuminate\Support\Facades\DB;

/**
 * "Use on several servers" (D170, contract-2 §4.4). Nothing restarts: the
 * running server changes its claim in place, and another one waits until
 * that is done. Whoever turns it on was told that the app has to handle it.
 */
final readonly class ShareVolumeAcrossServers
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, Volume $volume, AuditActor $actor): void
    {
        DB::transaction(function () use ($instance, $volume, $actor): void {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment'])->lockForUpdate()->firstOrFail();
            $volume = Volume::query()->whereKey($volume->id)->where('service_instance_id', $instance->id)->whereNull('removed_at')->lockForUpdate()->firstOrFail();

            if ($volume->onSeveralServers()) {
                return;
            }

            $refusal = VolumeAccessRules::refusal($instance, $volume);

            if ($refusal !== null) {
                throw DomainRuleViolation::on('volume', $refusal);
            }

            $server = (int) $volume->server_id;
            // Pausing works on one server only.
            $volume->forceFill(['access' => VolumeAccess::SeveralServers, 'server_id' => null, 'backup_consistency' => VolumeConsistency::Live])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::VolumeSharedAcrossServers,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: ['volume' => $volume->public_id, 'path' => $volume->mount_path, 'storage' => $volume->storage?->name, 'environment' => $instance->environment->public_id],
            ));
            NodeStateInvalidated::servers([$server]);
            CanvasChanged::forInstance($instance);
        });
    }
}
