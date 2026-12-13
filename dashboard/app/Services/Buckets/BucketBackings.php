<?php

declare(strict_types=1);

namespace App\Services\Buckets;

use App\Data\Services\BucketSource;
use App\Data\Variables\VariableTargetRow;
use App\Drivers\StorageEngines\StorageEngines;
use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\Buckets\StorageProvider;
use App\Enums\EnvironmentKind;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\Environment;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Variable;
use App\Services\Crypto\SealedColumns;
use App\Services\Variables\ProductionSecretPolicy;
use App\Services\Variables\VariableStore;
use App\Support\Buckets\BackingVariables;
use App\Support\PublicId;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;
use SensitiveParameter;

/**
 * Where a Bucket service's files are, per environment (D150): the steps
 * shared by the backing actions, previews and imports. Apps reach a
 * Bucket service through its own variables (`${{storage.S3_ENDPOINT}}`,
 * D144 (4)), so moving the files means rewriting those rows for one
 * environment: the provider's address and keys, or the driver's values
 * for the bucket on the server. Connections and the app don't change.
 * Callers own the transaction and authorization.
 */
final readonly class BucketBackings
{
    public function __construct(
        private SealedColumns $sealed,
        private VariableStore $variables,
        private StorageEngines $storage,
        private ProductionSecretPolicy $secretPolicy,
    ) {}

    /**
     * Seals the provider's keys into the row (a fresh data key) and records
     * the access key's last four characters for display. The caller saves.
     */
    public function sealKeys(BucketBacking $backing, #[SensitiveParameter] string $accessKeyId, #[SensitiveParameter] string $secretAccessKey): void
    {
        // The data key is wrapped for the row's public id: give a new row its id first.
        if (($backing->public_id ?? '') === '') {
            $backing->public_id = PublicId::generate(BucketBacking::publicIdPrefix());
        }

        $dek = $this->sealed->newKey($backing);
        $this->sealed->sealJson($backing, 'secret', ['accessKeyId' => $accessKeyId, 'secretAccessKey' => $secretAccessKey], $dek);
        $backing->access_key_hint = substr($accessKeyId, -4);
    }

    /**
     * @return array{accessKeyId: string, secretAccessKey: string}
     *
     * @throws DomainRuleViolation when the keys can't be opened
     */
    public function keys(BucketBacking $backing): array
    {
        $values = $this->sealed->revealJson($backing, 'secret');
        $access = $values['accessKeyId'] ?? '';
        $secret = $values['secretAccessKey'] ?? '';

        if ($access === '' || $secret === '') {
            throw DomainRuleViolation::on('accessKeyId', 'The stored keys for this provider are missing. Enter them again.');
        }

        return ['accessKeyId' => $access, 'secretAccessKey' => $secret];
    }

    /**
     * The files live at the provider now: apps get its address and keys
     * (a staged change: they switch with the next deploy, and the bucket on
     * the server stops then; its volume stays).
     */
    public function activate(BucketBacking $backing, ?User $actor = null): void
    {
        $backing->loadMissing('serviceInstance.environment.project', 'serviceInstance.service');
        $instance = $backing->serviceInstance;

        if ($backing->status !== BucketBackingStatus::Active) {
            $backing->transitionTo(BucketBackingStatus::Active);
        }

        $instance->forceFill(['storage_provider' => $backing->provider])->save();
        $this->pointAtProvider($backing, $actor);
    }

    /**
     * The files are back on the server: apps get the bucket on the server
     * again (staged) and the provider's keys are forgotten with the row.
     */
    public function finishReturn(BucketBacking $backing, ?User $actor = null): void
    {
        $backing->loadMissing('serviceInstance.environment.project', 'serviceInstance.service');
        $instance = $backing->serviceInstance;

        $instance->forceFill(['storage_provider' => null])->save();
        $this->pointAtServer($instance, $actor);
        $backing->delete();
    }

    /**
     * A preview of an environment whose files live at a provider (D150):
     * its own empty bucket on the server, unless the backing opted in to
     * previews using the provider too. Never when "production secrets must
     * differ from preview" is on: the provider's keys would be the same.
     */
    public function inherit(ServiceInstance $template, ServiceInstance $instance, Environment $environment, ?User $actor = null): void
    {
        if ($environment->kind !== EnvironmentKind::Preview || ! $template->storedAtProvider()) {
            return;
        }

        $template->loadMissing('bucketBacking');
        $source = $template->bucketBacking;
        $environment->loadMissing('project');

        if (! $source instanceof BucketBacking || ! $source->previews_inherit || $source->status !== BucketBackingStatus::Active || $this->secretPolicy->enabled($environment->project)) {
            return;
        }

        $keys = $this->keys($source);
        $this->adopt($instance, $source->provider, $source->endpoint, $source->region, $source->path_style, $source->buckets, $keys['accessKeyId'], $keys['secretAccessKey'], $actor, $source->allow_private_network, $source->checked_at);
    }

    /**
     * The instance uses files that already live at the provider, without a
     * copy (previews that opted in, imports that keep the files where they
     * are): the row starts active and apps get the provider (staged).
     *
     * @param  array<string, string>  $buckets  bucket of the service => bucket at the provider
     */
    public function adopt(
        ServiceInstance $instance,
        StorageProvider $provider,
        string $endpoint,
        string $region,
        bool $pathStyle,
        array $buckets,
        #[SensitiveParameter] string $accessKeyId,
        #[SensitiveParameter] string $secretAccessKey,
        ?User $actor = null,
        bool $allowPrivateNetwork = false,
        ?CarbonInterface $checkedAt = null,
    ): BucketBacking {
        $backing = new BucketBacking([
            'team_id' => $instance->team_id,
            'service_instance_id' => $instance->id,
            'provider' => $provider,
            'endpoint' => $endpoint,
            'region' => $region,
            'path_style' => $pathStyle,
            'allow_private_network' => $allowPrivateNetwork,
            'buckets' => $buckets,
            'created_by' => $actor?->id,
        ]);
        $backing->status = BucketBackingStatus::Active;
        $backing->forceFill(['checked_at' => $checkedAt, 'activated_at' => now()]);
        $this->sealKeys($backing, $accessKeyId, $secretAccessKey);
        $backing->save();

        $instance->forceFill(['storage_provider' => $provider])->save();
        $instance->setRelation('bucketBacking', $backing);
        $backing->setRelation('serviceInstance', $instance);
        $this->pointAtProvider($backing, $actor);

        return $backing;
    }

    /**
     * Rewrites the environment's backing variables of the service with the
     * provider's address and keys.
     */
    public function pointAtProvider(BucketBacking $backing, ?User $actor = null): void
    {
        $backing->loadMissing('serviceInstance.environment.project', 'serviceInstance.service');
        $keys = $this->keys($backing);

        $this->rewrite($backing->serviceInstance, [
            'S3_ENDPOINT' => [$backing->endpoint, VariableType::Config],
            'S3_REGION' => [$backing->region, VariableType::Config],
            'S3_ACCESS_KEY_ID' => [$keys['accessKeyId'], VariableType::Secret],
            'S3_SECRET_ACCESS_KEY' => [$keys['secretAccessKey'], VariableType::Secret],
            'S3_FORCE_PATH_STYLE' => [$backing->path_style ? 'true' : 'false', VariableType::Config],
        ], $actor);
    }

    /**
     * Rewrites the environment's backing variables of the service with the
     * storage engine's values (its own address and root keys, D144 (4)).
     */
    public function pointAtServer(ServiceInstance $instance, ?User $actor = null): void
    {
        $instance->loadMissing('environment.project', 'service');
        $source = $instance->service->source;

        if (! $source instanceof BucketSource) {
            return;
        }

        $values = [];

        foreach ($this->storage->for($source->engine)->variables() as $variable) {
            if (BackingVariables::managed($variable->key)) {
                $values[$variable->key] = [$variable->value, $variable->type];
            }
        }

        $this->rewrite($instance, $values, $actor);
    }

    /**
     * @param  array<string, array{string, VariableType}>  $values  key => value and type
     */
    private function rewrite(ServiceInstance $instance, #[SensitiveParameter] array $values, ?User $actor): void
    {
        $environment = $instance->environment;
        $project = $environment->project;
        $service = $instance->service;
        $target = [VariableTargetRow::environment($environment->id)];

        $this->variables->write($project, function () use ($project, $service, $environment, $values, $target, $actor): void {
            foreach ($values as $key => [$value, $type]) {
                $rows = Variable::query()
                    ->where('project_id', $project->id)
                    ->where('service_id', $service->id)
                    ->whereNull('connection_id')
                    ->where('key', $key)
                    ->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $environment->id))
                    ->lockForUpdate()
                    ->get();

                foreach ($rows as $row) {
                    $row->targets()->where('environment_id', $environment->id)->delete();

                    if (! $row->targets()->exists()) {
                        $row->delete();
                    }
                }

                $this->variables->create($project, $service, $key, $value, $type, $target, actor: $actor);
            }
        });
    }
}
