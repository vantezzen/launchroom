<?php

declare(strict_types=1);

namespace App\Actions\Deployments;

use App\Actions\Environments\DiscardChanges;
use App\Data\Audit\AuditActor;
use App\Data\Deployments\SettingsUndoData;
use App\Data\Deployments\SettingsUndoItemData;
use App\Exceptions\DomainRuleViolation;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\EnvironmentRevision;
use App\Models\User;
use App\Queries\SettingsUndo;
use Illuminate\Support\Facades\DB;

/**
 * "Undo this change" on a failed deployment (D176, docs/04 §8): the changed
 * settings go back to those of the version still live, through "Revert to
 * revision N" ({@see DiscardChanges}) limited to what SettingsUndo lists,
 * and are deployed. With other changes staged the undo only joins them, so
 * it never ships somebody's unreviewed work.
 *
 * Returns the service's new deployment, or null when only staged.
 */
final readonly class UndoSettingsChange
{
    public function __construct(
        private SettingsUndo $undo,
        private DiscardChanges $discard,
        private DeployEnvironment $deploy,
    ) {}

    public function handle(Deployment $failed, User $user, AuditActor $actor): ?Deployment
    {
        return DB::transaction(function () use ($failed, $user, $actor): ?Deployment {
            $environment = Environment::query()->whereKey($failed->environment_id)->lockForUpdate()->firstOrFail();
            // Read again under the lock: the page may be older than the settings.
            $failed = Deployment::query()->whereKey($failed->id)->firstOrFail();
            $undo = $this->undo->for($failed);
            $live = $this->undo->liveRevision($failed);

            if (! $undo instanceof SettingsUndoData || ! $live instanceof EnvironmentRevision) {
                throw DomainRuleViolation::on('deployment', 'There is no change left to undo. The settings or the service changed since this deployment failed.');
            }

            $this->discard->handle($environment, array_map(static fn (SettingsUndoItemData $item): string => $item->path, $undo->items), $actor, $live);

            if ($undo->stagesOnly) {
                return null;
            }

            $what = count($undo->items) === 1 ? $undo->items[0]->label : count($undo->items).' changes';

            foreach ($this->deploy->handle($environment, $user, $actor, "Undo: {$what}")->deployments as $created) {
                if ($created->service_instance_id === $failed->service_instance_id) {
                    return $created;
                }
            }

            return null;
        });
    }
}
