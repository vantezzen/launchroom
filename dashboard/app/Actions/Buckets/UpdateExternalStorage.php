<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Buckets\UpdateExternalStorageInput;
use App\Enums\AuditAction;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Buckets\BucketBackings;
use App\Services\Buckets\ExternalBucketCheck;
use App\Services\Variables\ProductionSecretPolicy;
use Illuminate\Support\Facades\DB;

/**
 * Changes how a Bucket service's files at a provider are reached (D150):
 * new keys (listed with first, then sealed and written to the
 * environment's variables as a staged change), and whether new previews
 * use the provider too. Previews that exist keep what they have.
 */
final readonly class UpdateExternalStorage
{
    public function __construct(
        private ExternalBucketCheck $check,
        private BucketBackings $backings,
        private ProductionSecretPolicy $secretPolicy,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, UpdateExternalStorageInput $input, User $user, AuditActor $actor): BucketBacking
    {
        $instance->loadMissing(['service', 'environment.project', 'bucketBacking']);
        $current = $instance->bucketBacking ?? throw DomainRuleViolation::conflict('Its files aren’t at a provider here.');
        $keys = $input->accessKeyId !== null && $input->accessKeyId !== '' && $input->secretAccessKey !== null && $input->secretAccessKey !== '';

        if (($input->accessKeyId !== null && $input->accessKeyId !== '') !== ($input->secretAccessKey !== null && $input->secretAccessKey !== '')) {
            throw DomainRuleViolation::on('secretAccessKey', 'Enter the access key and its secret together.');
        }

        if ($input->previewsInherit === true && $this->secretPolicy->enabled($instance->environment->project)) {
            throw DomainRuleViolation::on('previewsInherit', 'Previews can’t share these keys while production secrets must differ from preview in this project.');
        }

        if ($keys) {
            $this->check->check($current->endpoint, $current->region, $current->path_style, array_values(array_unique(array_values($current->buckets))), (string) $input->accessKeyId, (string) $input->secretAccessKey, $current->allow_private_network);
        }

        $backing = DB::transaction(function () use ($instance, $input, $keys, $user): BucketBacking {
            $backing = BucketBacking::query()->where('service_instance_id', $instance->id)->with('serviceInstance.environment.project', 'serviceInstance.service')->lockForUpdate()->firstOrFail();

            if ($input->previewsInherit !== null) {
                $backing->previews_inherit = $input->previewsInherit;
            }

            if ($keys) {
                $this->backings->sealKeys($backing, (string) $input->accessKeyId, (string) $input->secretAccessKey);
                $backing->forceFill(['checked_at' => now()]);
            }

            $backing->save();

            if ($keys && $backing->status->appsUseProvider()) {
                $this->backings->pointAtProvider($backing, $user);
            }

            return $backing;
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceStorageChanged,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: [
                'environment' => $instance->environment->public_id,
                ...($keys ? ['keys' => 'replaced'] : []),
                ...($input->previewsInherit !== null ? ['previewsInherit' => $input->previewsInherit] : []),
            ],
        ));
        CanvasChanged::forService($instance->service);

        return $backing;
    }
}
