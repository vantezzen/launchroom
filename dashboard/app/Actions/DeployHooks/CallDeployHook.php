<?php

declare(strict_types=1);

namespace App\Actions\DeployHooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Deployments\DeployRef;
use App\Actions\Deployments\RedeployService;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Services\GitSource;
use App\Enums\AuditAction;
use App\Enums\DeploymentTrigger;
use App\Models\DeployHook;
use App\Models\Deployment;
use App\Models\User;

/**
 * A deploy hook was called (D124, docs/16 §1.5): its service deploys as the
 * hook's robot, a git service the head of its tracked branch (a fresh build,
 * which is what a CMS rebuild needs), any other service again. The caller
 * has checked the secret; refusals (staged references, not deployed yet)
 * surface as DomainRuleViolation with the sentence the dashboard shows.
 */
final readonly class CallDeployHook
{
    public function __construct(
        private DeployRef $deployRef,
        private RedeployService $redeploy,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(DeployHook $hook, ?string $ip): Deployment
    {
        $hook->loadMissing(['robot', 'serviceInstance.service', 'serviceInstance.environment']);
        $instance = $hook->serviceInstance;
        /** @var User $robot */
        $robot = $hook->robot;
        $actor = AuditActor::user($robot, $ip);

        $deployment = $instance->service->source instanceof GitSource
            ? $this->deployRef->handle($instance, null, null, $robot, $actor)
            : $this->redeploy->handle($instance, null, $robot, $actor, DeploymentTrigger::Api);

        $hook->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->save();

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::DeployHookCalled,
            actor: $actor,
            teamId: $hook->team_id,
            subjectType: 'deploy_hook',
            subjectId: $hook->public_id,
            meta: ['deployment' => $deployment->public_id],
        ));

        return $deployment;
    }
}
