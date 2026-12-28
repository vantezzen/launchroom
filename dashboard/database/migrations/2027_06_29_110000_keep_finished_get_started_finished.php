<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Get started also covers alerts and automatic updates now (D181). Whoever
 * finished it before isn't sent back: the new parts count as skipped and
 * the sidebar entry stays away. The page keeps offering them, and a
 * checklist still under way simply shows them. Team checklists end with the
 * first live app, so they need nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('instance_settings')->get() as $row) {
            $onboarding = is_string($row->onboarding) ? json_decode($row->onboarding, true) : null;
            $onboarding = is_array($onboarding) ? $onboarding : [];
            $skipped = is_array($onboarding['skipped'] ?? null) ? array_filter($onboarding['skipped'], is_string(...)) : [];
            $confirmed = is_array($onboarding['domainConfirmed'] ?? null) ? $onboarding['domainConfirmed'] : [];

            $done = [
                'domain' => $row->apps_domain !== null && ($confirmed['domain'] ?? null) === $row->apps_domain,
                'github' => DB::table('github_installations')->whereNull('removed_at')->whereNull('suspended_at')->exists(),
                'backups' => $row->recovery_public_key !== null && $row->recovery_kit_confirmed_at !== null
                    && DB::table('backup_destinations')->whereNull('team_id')->exists() && DB::table('backup_destinations')->whereNotNull('team_id')->exists(),
            ];
            $open = array_filter($done, static fn (bool $isDone, string $step): bool => ! $isDone && ! in_array($step, $skipped, true), ARRAY_FILTER_USE_BOTH);

            if ($open !== [] || ! DB::table('service_instances')->whereNotNull('active_deployment_id')->exists()) {
                continue;
            }

            $onboarding['skipped'] = array_values(array_unique([...$skipped, 'alerts']));
            $onboarding['manualUpdates'] = true;

            // Everything was done, so the entry had left the sidebar by itself.
            if (! in_array(false, $done, true)) {
                $onboarding['dismissedAt'] ??= now()->toIso8601ZuluString();
            }

            DB::table('instance_settings')->where('id', $row->id)->update(['onboarding' => json_encode($onboarding, JSON_THROW_ON_ERROR)]);
        }
    }

    public function down(): void
    {
        // Data only: older code ignores the extra values.
    }
};
