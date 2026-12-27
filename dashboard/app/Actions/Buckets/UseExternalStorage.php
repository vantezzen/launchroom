<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Buckets\ExternalStorageInput;
use App\Data\Buckets\RemoteBucketInput;
use App\Data\Services\BucketSource;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\DomainKind;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\Domain;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Buckets\BackingCopyTasks;
use App\Services\Buckets\BucketBackings;
use App\Services\Buckets\ExternalBucketCheck;
use App\Support\S3\S3Location;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a Bucket service's files at an S3-compatible provider in one
 * environment (D150, docs/14 §16). The buckets there are listed with the
 * keys first (read only, through the address guard); then either the files
 * on the server are copied there (object_copy, resumable) and the switch
 * waits for the copy, or the environment switches at once. The switch is a
 * staged change: with the next deploy apps get the provider's address and
 * keys and the bucket on the server stops. Its volume stays: launchroom
 * never deletes the files on the server by itself.
 */
final readonly class UseExternalStorage
{
    public function __construct(
        private ExternalBucketCheck $check,
        private BucketBackings $backings,
        private BackingCopyTasks $copies,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, ExternalStorageInput $input, User $user, AuditActor $actor): BucketBacking
    {
        $instance->loadMissing(['service', 'environment']);
        $source = $instance->service->source;

        if (! $source instanceof BucketSource) {
            throw DomainRuleViolation::on('provider', 'Only Bucket services keep files at a provider.');
        }

        if ($input->allowPrivateNetwork && ! $user->is_instance_owner) {
            throw DomainRuleViolation::on('allowPrivateNetwork', 'Only an instance owner can allow storage on a private network (docs/09 R5).');
        }

        $buckets = $this->buckets($source, $input->buckets);
        $region = strtolower(trim($input->region));

        if (preg_match(S3Location::REGION_PATTERN, $region) !== 1) {
            throw DomainRuleViolation::on('region', 'Regions are lowercase letters, digits and dashes (for example auto, fsn1 or us-east-1).');
        }

        // Read only, before anything is stored: every bucket must list with these keys.
        $endpoint = $this->check->check($input->endpoint, $region, $input->pathStyle, array_values(array_unique(array_values($buckets))), $input->accessKeyId, $input->secretAccessKey, $input->allowPrivateNetwork);

        $backing = DB::transaction(function () use ($instance, $input, $buckets, $region, $endpoint, $user): BucketBacking {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment', 'domains'])->lockForUpdate()->firstOrFail();

            if ($instance->removed_at !== null) {
                throw DomainRuleViolation::on('provider', 'This service is being removed from the environment.');
            }

            if (BucketBacking::query()->where('service_instance_id', $instance->id)->exists()) {
                throw DomainRuleViolation::conflict('Its files are already stored at a provider here, or a move is running.');
            }

            // A domain serves files through the bucket on the server, which stops.
            if ($instance->domains->contains(static fn (Domain $domain): bool => $domain->kind === DomainKind::Custom)) {
                throw DomainRuleViolation::on('provider', 'Remove its domain first: with the files at a provider, use the provider’s own public address.');
            }

            // Nothing to copy from a bucket that never ran here.
            $copy = $input->copyFiles && ($instance->active_deployment_id !== null || $instance->deployments()->exists());

            $backing = new BucketBacking([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'provider' => $input->provider,
                'endpoint' => $endpoint,
                'region' => $region,
                'path_style' => $input->pathStyle,
                'allow_private_network' => $input->allowPrivateNetwork,
                'buckets' => $buckets,
                'copy_files' => $copy,
                'created_by' => $user->id,
            ]);
            $backing->status = $copy ? BucketBackingStatus::Copying : BucketBackingStatus::Active;
            $backing->forceFill(['checked_at' => now()]);
            $backing->setRelation('serviceInstance', $instance);
            $this->backings->sealKeys($backing, $input->accessKeyId, $input->secretAccessKey);
            $backing->save();

            if ($copy) {
                $backing->copy_task_ids = $this->copies->toProvider($backing);
                $backing->save();
            } else {
                $backing->forceFill(['activated_at' => now()])->save();
                $this->backings->activate($backing, $user);
            }

            return $backing;
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceStorageMoved,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: [
                'environment' => $instance->environment->public_id,
                'to' => $input->provider->value,
                'endpoint' => $endpoint,
                'copy' => $backing->copy_files,
                ...($input->allowPrivateNetwork ? ['privateNetwork' => true] : []),
            ],
        ));
        CanvasChanged::forService($instance->service);

        return $backing;
    }

    /**
     * The bucket at the provider for every bucket of the service: the
     * same name unless the input maps it.
     *
     * @param  list<RemoteBucketInput>  $mapped
     * @return array<string, string>
     */
    private function buckets(BucketSource $source, array $mapped): array
    {
        $out = [];

        foreach ($source->names() as $name) {
            $out[$name] = $name;
        }

        foreach ($mapped as $bucket) {
            if (! isset($out[$bucket->name])) {
                throw DomainRuleViolation::on('buckets', "{$bucket->name} isn’t a bucket of this service.");
            }

            if (str_contains($bucket->remote, '..')) {
                throw DomainRuleViolation::on('buckets', 'Bucket names are 3–63 lowercase letters, digits, dots and dashes.');
            }

            $out[$bucket->name] = $bucket->remote;
        }

        if ($out === []) {
            throw DomainRuleViolation::on('buckets', 'Add a bucket to the service first.');
        }

        ksort($out);

        return $out;
    }
}
