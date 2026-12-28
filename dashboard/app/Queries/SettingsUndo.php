<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Deployments\SettingsUndoData;
use App\Data\Deployments\SettingsUndoItemData;
use App\Data\Specs\ChangeItem;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\VariableSpec;
use App\Enums\ChangeKind;
use App\Enums\DeploymentPurpose;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\EnvironmentRevision;
use App\Services\Databases\PasswordEnv;
use App\Support\Changes\ServiceChanges;
use App\Support\Changes\SpecDiff;
use App\Support\Deployments\DeploymentTitles;

/**
 * What "Undo this change" would restore after a failed deployment (D176,
 * docs/04 §8): the settings of the service that differ between the version
 * still live and the one that failed. A setting somebody changed again
 * since is newer work and stays, and so does what an undo can't or
 * shouldn't take back (shared variables other services use, volumes).
 */
final readonly class SettingsUndo
{
    public function __construct(
        private CurrentEnvironmentSpec $currentSpec,
        private PasswordEnv $databasePasswords,
    ) {}

    public function for(Deployment $failed): ?SettingsUndoData
    {
        $live = $this->liveRevision($failed);

        $applied = $failed->revision?->spec;

        if (! $live instanceof EnvironmentRevision || ! $applied instanceof EnvironmentSpec) {
            return null;
        }

        $environment = Environment::query()->whereKey($failed->environment_id)->with(['project', 'lastAppliedRevision'])->firstOrFail();
        $current = $this->currentSpec->get($environment);
        $newer = array_map(static fn (ChangeItem $item): string => $item->path, SpecDiff::between($applied, $current)->items);
        $items = [];
        $kept = [];

        foreach ($this->changes($failed, $live) as $item) {
            $label = DeploymentTitles::label($item);
            $reason = match (true) {
                in_array($item->path, $newer, true) || $this->replaced($item, $live, $applied, $current, $failed->serviceInstance->service->public_id) => 'It was changed again since, and that change stays.',
                str_starts_with($item->path, 'sharedVariables.') => 'Other services can use this shared variable, so it stays.',
                str_contains($item->path, '.volumes.') => 'Volumes stay as they are, because they hold data.',
                default => null,
            };

            if ($reason === null) {
                $items[] = new SettingsUndoItemData($item->path, $label);
            } else {
                $kept[] = "{$label}. {$reason}";
            }
        }

        if ($items === []) {
            return null;
        }

        return new SettingsUndoData(
            items: $items,
            kept: $kept,
            stagesOnly: ! SpecDiff::between($environment->lastAppliedRevision?->spec, $current)->isEmpty(),
            changesOtherEnvironments: array_any($items, static fn (SettingsUndoItemData $item): bool => str_ends_with($item->path, '.source'))
                && Environment::query()->where('project_id', $environment->project_id)->whereKeyNot($environment->id)->exists(),
        );
    }

    /**
     * Whether the failed deployment changed settings an undo could restore,
     * without reading what is staged (the live status asks often).
     */
    public function mayOffer(Deployment $failed): bool
    {
        $live = $this->liveRevision($failed);

        return $live instanceof EnvironmentRevision && array_any(
            $this->changes($failed, $live),
            static fn (ChangeItem $item): bool => ! str_starts_with($item->path, 'sharedVariables.') && ! str_contains($item->path, '.volumes.'),
        );
    }

    /**
     * The revision of the version still live, when $failed is the service's
     * newest deployment and deployed newer settings than that.
     */
    public function liveRevision(Deployment $failed): ?EnvironmentRevision
    {
        if ($failed->status !== DeploymentStatus::Failed || $failed->purpose !== DeploymentPurpose::Release || $failed->trigger === DeploymentTrigger::Rollback) {
            return null;
        }

        $failed->loadMissing(['revision', 'serviceInstance.service', 'serviceInstance.activeDeployment.revision']);
        $live = $failed->serviceInstance->activeDeployment?->revision;

        if ($failed->serviceInstance->stopped_at !== null || $live === null || $failed->revision === null || $live->number >= $failed->revision->number) {
            return null;
        }

        $newest = Deployment::query()
            ->where('service_instance_id', $failed->service_instance_id)
            ->where('purpose', DeploymentPurpose::Release->value)
            ->max('id');

        return $newest === $failed->id ? $live : null;
    }

    /** A removed variable whose name a variable added after the failed deployment has taken. */
    private function replaced(ChangeItem $item, EnvironmentRevision $live, EnvironmentSpec $failed, EnvironmentSpec $current, string $service): bool
    {
        if ($item->kind !== ChangeKind::Removed || ! str_contains($item->path, '.variables.')) {
            return false;
        }

        $removed = $live->spec->service($service)->variables[substr($item->path, (int) strrpos($item->path, '.') + 1)] ?? null;
        $added = array_diff_key($current->service($service)->variables ?? [], $failed->service($service)->variables ?? []);

        return $removed instanceof VariableSpec && array_any($added, static fn (VariableSpec $variable): bool => $variable->key === $removed->key);
    }

    /**
     * @return list<ChangeItem> only what a deployment applies: a name, an icon or a domain can't fail one
     */
    private function changes(Deployment $failed, EnvironmentRevision $live): array
    {
        if ($failed->revision === null) {
            return [];
        }

        $instance = $failed->serviceInstance;
        $applied = $failed->revision->spec;

        return array_values(array_filter(
            ServiceChanges::between($live->spec, $applied, $instance->service->public_id),
            // PHP extensions follow from the connections and go back with them.
            // A database's changed password (D180) wasn't part of the deploy, and the one before no longer works.
            fn (ChangeItem $item): bool => $item->effect->needsDeployment() && ! str_ends_with($item->path, '.phpExtensions')
                && ! $this->databasePasswords->isChange($instance, $item, $live->spec, $applied),
        ));
    }
}
