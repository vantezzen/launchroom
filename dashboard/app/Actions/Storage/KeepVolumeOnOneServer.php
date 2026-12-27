<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Storage\VolumeAccess;
use App\Events\CanvasChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Volumes\VolumeAccessRules;
use Illuminate\Support\Facades\DB;

/** The way back: one server uses the volume again, the one its service runs on (D170, contract-2 §4.4). */
final readonly class KeepVolumeOnOneServer
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, Volume $volume, AuditActor $actor): void
    {
        DB::transaction(function () use ($instance, $volume, $actor): void {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment'])->lockForUpdate()->firstOrFail();
            $volume = Volume::query()->whereKey($volume->id)->where('service_instance_id', $instance->id)->whereNull('removed_at')->lockForUpdate()->firstOrFail();

            if (! $volume->onSeveralServers()) {
                return;
            }

            $refusal = VolumeAccessRules::keepRefusal($instance, $volume);

            if ($refusal !== null) {
                throw DomainRuleViolation::on('volume', $refusal);
            }

            $servers = $volume->storage?->servers()->pluck('server_id')->all() ?? [];
            $server = VolumeAccessRules::servers($volume)[0] ?? $volume->taskServer()?->id;

            if ($server === null) {
                throw DomainRuleViolation::on('volume', 'No server can reach this data right now. Try again once its storage is connected.');
            }

            $volume->forceFill(['access' => VolumeAccess::OneServer, 'server_id' => $server])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::VolumeKeptOnOneServer,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: ['volume' => $volume->public_id, 'path' => $volume->mount_path, 'storage' => $volume->storage?->name, 'environment' => $instance->environment->public_id],
            ));
            NodeStateInvalidated::servers([$server, ...array_filter($servers, is_int(...))]);
            CanvasChanged::forInstance($instance);
        });
    }
}
