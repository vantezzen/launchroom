<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use Spatie\LaravelData\Data;

/**
 * "Undo this change" on a failed deployment (D176): the settings that
 * changed since the version that is still live, and what an undo leaves.
 */
final class SettingsUndoData extends Data
{
    /**
     * @param  list<SettingsUndoItemData>  $items  go back to the live version's settings
     * @param  list<string>  $kept  changed too, but not undone: one sentence each
     */
    public function __construct(
        public array $items,
        public array $kept,
        /** Other changes are staged: the undo joins them for review instead of deploying. */
        public bool $stagesOnly,
        /** The source is the same in every environment, so the others get it as a staged change. */
        public bool $changesOtherEnvironments,
    ) {}
}
