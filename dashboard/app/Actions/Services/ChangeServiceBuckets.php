<?php

declare(strict_types=1);

namespace App\Actions\Services;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Services\BucketSettings;
use App\Data\Services\BucketSource;
use App\Data\Services\ChangeBucketsData;
use App\Enums\AuditAction;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Service;
use App\Support\Audit\AuditNames;
use Illuminate\Support\Facades\DB;

/**
 * Changes a Bucket service's buckets (D144). The list is part of the
 * source, shared by every environment and staged like an image change:
 * launchroomd creates new buckets and sets their access with the next
 * deploy. A bucket left out of the list is no longer managed, but neither
 * it nor its files are deleted: launchroomd never deletes a bucket.
 */
final readonly class ChangeServiceBuckets
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Service $service, ChangeBucketsData $data, AuditActor $actor): Service
    {
        return DB::transaction(function () use ($service, $data, $actor): Service {
            $service = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            $source = $service->source;

            if (! $source instanceof BucketSource) {
                throw DomainRuleViolation::on('buckets', 'Only Bucket services have buckets.');
            }

            $next = new BucketSource($source->engine, $source->version, $data->buckets);
            $next->assertUsable();

            if ($next->toArray() === $source->toArray()) {
                return $service;
            }

            $service->forceFill(['source' => $next])->save();

            $describe = static fn (BucketSource $bucketSource): array => array_map(
                static fn (BucketSettings $bucket): string => $bucket->name.($bucket->public ? ' (public)' : ''),
                $bucketSource->buckets,
            );

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServiceBucketsChanged,
                actor: $actor,
                teamId: $service->team_id,
                subjectType: 'service',
                subjectId: $service->public_id,
                meta: [...AuditNames::service($service), 'from' => $describe($source), 'to' => $describe($next)],
            ));
            CanvasChanged::forService($service);

            return $service;
        });
    }
}
