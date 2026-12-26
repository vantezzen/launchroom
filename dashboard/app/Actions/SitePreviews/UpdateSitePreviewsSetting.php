<?php

declare(strict_types=1);

namespace App\Actions\SitePreviews;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Models\InstanceSettings;
use Illuminate\Support\Facades\DB;

/**
 * Turns site previews on or off for the whole instance (D166). Off stops
 * new captures and fallbacks; pictures already taken stay until they are
 * pruned with their deployments.
 */
final readonly class UpdateSitePreviewsSetting
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(bool $enabled, AuditActor $actor): InstanceSettings
    {
        [$settings, $changed] = DB::transaction(static function () use ($enabled): array {
            $settings = InstanceSettings::lockedForUpdate();
            $changed = $settings->site_previews !== $enabled;
            $settings->forceFill(['site_previews' => $enabled])->save();

            return [$settings, $changed];
        });

        if ($changed) {
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::SitePreviewsChanged,
                actor: $actor,
                subjectType: 'instance',
                subjectId: 'instance',
                meta: ['enabled' => $enabled],
            ));
        }

        return $settings;
    }
}
