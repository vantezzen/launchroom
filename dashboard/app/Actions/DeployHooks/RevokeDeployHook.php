<?php

declare(strict_types=1);

namespace App\Actions\DeployHooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Models\DeployHook;
use Illuminate\Support\Facades\DB;

/**
 * Revokes a deploy hook: its URL stops working at once. The robot row stays,
 * so deployments it started still name it.
 */
final readonly class RevokeDeployHook
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(DeployHook $hook, AuditActor $actor): void
    {
        DB::transaction(function () use ($hook, $actor): void {
            $hook->delete();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DeployHookRevoked,
                actor: $actor,
                teamId: $hook->team_id,
                subjectType: 'deploy_hook',
                subjectId: $hook->public_id,
                meta: ['name' => $hook->name],
            ));
        });
    }
}
