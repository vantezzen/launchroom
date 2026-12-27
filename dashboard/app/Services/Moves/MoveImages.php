<?php

declare(strict_types=1);

namespace App\Services\Moves;

use App\Data\Services\ImageSource;
use App\Data\Specs\ServiceSpec;
use App\Enums\DaemonTaskStatus;
use App\Enums\Moves\MoveImagePlatform;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Moves\ServerMoveItem;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\AppUpdates\ImageRegistry;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Registry\UpstreamAuth;
use App\Services\Registry\UpstreamRegistryError;
use App\Services\Tasks\RunOnceTasks;
use App\Support\Images\ImageReference;
use App\Support\ServerPlatform;

/**
 * The image a moving service will run on its new server, and whether that
 * server has it: loaded there before the service stops (docs/14 §13.2).
 */
final readonly class MoveImages
{
    public function __construct(
        private DeploymentFactory $factory,
        private ImageRegistry $registry,
        private RunOnceTasks $runOnce,
    ) {}

    /** What the deployment on the target will run; null when nothing runs there. */
    public function image(ServerMoveItem $item, ServiceInstance $instance): ?string
    {
        if ($instance->storage_provider !== null || $instance->active_deployment_id === null) {
            return null;
        }

        if ($item->prebuild_deployment_id !== null) {
            return $this->imageOf($item->prebuild_deployment_id);
        }

        $spec = $this->spec($instance);

        if ($spec?->kind->requiresParent() === true) {
            return $this->parentImage($item, $instance) ?? $this->imageOf($instance->active_deployment_id);
        }

        return ($spec instanceof ServiceSpec ? $this->factory->knownImage($spec) : null) ?? $this->imageOf($instance->active_deployment_id);
    }

    public function load(ServiceInstance $instance, string $image, Server $target): ?DaemonTask
    {
        $deployment = Deployment::query()->find($instance->active_deployment_id);
        $spec = $this->spec($instance);

        return $deployment instanceof Deployment && $spec instanceof ServiceSpec ? $this->runOnce->loadImage($deployment, $image, $spec->scaling, $target) : null;
    }

    /** Why $task shows that the image can't run on $target, or null when it is there. */
    public function failure(DaemonTask $task, Server $target): ?string
    {
        // 126 and 127: the image is there, `true` isn't (scratch, distroless).
        if ($task->status === DaemonTaskStatus::Succeeded && in_array($task->result?->runOnce?->exitCode, [0, 126, 127], true)) {
            return null;
        }

        if ($task->status === DaemonTaskStatus::Succeeded) {
            return "Its image doesn’t start on {$target->name}. It may be for another processor.";
        }

        $error = strtolower($task->error ?? '');
        $has = static fn (string ...$parts): bool => array_any($parts, static fn (string $part): bool => str_contains($error, $part));

        return "{$target->name} couldn’t load its image: ".match (true) {
            $has('no space left') => 'its disk is full. Free up space there.',
            $has('platform', 'exec format') => 'the image has no version for its processor.',
            $has('registry didn\'t answer', 'timeout', 'timed out', 'no download progress', 'dial tcp', 'connection refused', 'didn’t answer') => 'it didn’t reach the image registry. Check its private network on its page.',
            $has('not found', 'manifest unknown', 'no such image') => 'the registry no longer has it. Deploy the service once, then try again.',
            $has('offline') => 'it was offline.',
            default => ($task->error === null || $task->error === '' ? 'the attempt ended without an answer.' : mb_substr($task->error, 0, 300)),
        };
    }

    /**
     * Whether an image someone else built runs on $platform. launchroom's
     * own images are left out: apps are rebuilt, databases and Buckets come
     * for every platform.
     */
    public function platform(ServiceInstance $instance, string $platform): MoveImagePlatform
    {
        $reference = $this->reference($instance);

        if (! $reference instanceof ImageReference || $reference->digest === null) {
            return MoveImagePlatform::Fits;
        }

        $auth = $this->registry->auth($instance->team_id, $reference);

        if (! $auth instanceof UpstreamAuth) {
            return MoveImagePlatform::Unknown;
        }

        try {
            $platforms = $this->registry->platforms($auth, $reference, $reference->digest);
        } catch (UpstreamRegistryError) {
            return MoveImagePlatform::Unreachable;
        }

        return match (true) {
            in_array($platform, $platforms, true) => MoveImagePlatform::Fits,
            $platforms === [] => MoveImagePlatform::Unknown,
            default => MoveImagePlatform::Missing,
        };
    }

    /** The sentence for an answer that ends the move before the stop. */
    public function platformProblem(MoveImagePlatform $answer, ServiceInstance $instance, Server $target): ?string
    {
        $name = $instance->service->name;
        $platform = ServerPlatform::of($target);

        return match ($answer) {
            MoveImagePlatform::Missing => "The image of {$name} has no {$platform} version, which {$target->name} needs.",
            MoveImagePlatform::Unreachable => ($this->reference($instance)->registry ?? 'The image registry')." gave no answer, so it’s unknown whether the image of {$name} runs on {$target->name}. Try again in a minute.",
            MoveImagePlatform::Unknown => "The image of {$name} doesn’t say which processors it’s for. If it has no {$platform} version, {$name} stops, doesn’t start on {$target->name} and goes back.",
            MoveImagePlatform::Fits => null,
        };
    }

    private function reference(ServiceInstance $instance): ?ImageReference
    {
        $source = $this->spec($instance)?->source();
        $image = $instance->active_deployment_id === null ? null : $this->imageOf($instance->active_deployment_id);

        if (! $source instanceof ImageSource || $image === null) {
            return null;
        }

        $digest = ImageReference::tryParse($image)?->digest;
        $reference = ImageReference::tryParse($source->reference);

        return $digest === null ? $reference : $reference?->withDigest($digest);
    }

    /** Workers and crons run their app's image, also one that was just rebuilt for the target. */
    private function parentImage(ServerMoveItem $item, ServiceInstance $instance): ?string
    {
        $parent = ServiceInstance::query()
            ->current()
            ->where('environment_id', $instance->environment_id)
            ->where('service_id', $instance->service->parent_service_id)
            ->first();

        if (! $parent instanceof ServiceInstance) {
            return null;
        }

        $rebuilt = ServerMoveItem::query()->where('server_move_id', $item->server_move_id)->where('service_instance_id', $parent->id)->value('prebuild_deployment_id');
        $id = is_int($rebuilt) ? $rebuilt : $parent->active_deployment_id;

        return $id === null ? null : $this->imageOf($id);
    }

    private function imageOf(int $deploymentId): ?string
    {
        $image = Deployment::query()->whereKey($deploymentId)->value('image');

        return is_string($image) ? $image : null;
    }

    private function spec(ServiceInstance $instance): ?ServiceSpec
    {
        return $instance->environment->lastAppliedRevision?->spec->service($instance->service->public_id);
    }
}
