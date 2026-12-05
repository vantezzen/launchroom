<?php

declare(strict_types=1);

namespace App\Actions\DeployHooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Api\CreateDeployHookInput;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Exceptions\DomainRuleViolation;
use App\Models\DeployHook;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Support\Api\NewDeployHook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates a deploy hook (D124, docs/16 §1.5): a robot of the team named
 * like the hook (so deployments say "Deployed by Contentful"), and a random
 * secret of which only the SHA-256 is kept. The URL with the secret is
 * returned once.
 */
final readonly class CreateDeployHook
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(User $creator, Team $team, CreateDeployHookInput $input, AuditActor $actor): NewDeployHook
    {
        $instance = ServiceInstance::query()
            ->where('team_id', $team->id)
            ->where('public_id', $input->target)
            ->current()
            ->with(['service', 'environment.project'])
            ->first()
            ?? throw DomainRuleViolation::on('target', 'That service isn’t in this team.');
        $name = mb_substr(trim($input->name), 0, 80);
        $secret = DeployHook::SECRET_PREFIX.Str::random(40);

        return DB::transaction(function () use ($creator, $team, $instance, $name, $secret, $actor): NewDeployHook {
            $robot = new User;
            $robot->forceFill([
                'name' => $name,
                'email' => 'hook-'.Str::lower(Str::random(24)).'@robots.launchroom.invalid',
                'password' => Hash::make(Str::random(64)),
                'robot_team_id' => $team->id,
                'robot_created_by_id' => $creator->id,
                'current_team_id' => $team->id,
            ])->save();

            $hook = new DeployHook([
                'team_id' => $team->id,
                'service_instance_id' => $instance->id,
                'robot_user_id' => $robot->id,
                'name' => $name,
                'secret_hash' => DeployHook::hash($secret),
                'hint' => DeployHook::SECRET_PREFIX.'…'.substr($secret, -4),
                'created_by' => $creator->id,
            ]);
            $hook->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DeployHookCreated,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'deploy_hook',
                subjectId: $hook->public_id,
                meta: [
                    'name' => $name,
                    'project' => $instance->environment->project->public_id,
                    'environment' => $instance->environment->public_id,
                    'service' => $instance->service->public_id,
                ],
            ));

            return new NewDeployHook($hook, url('/api/v1/hooks/'.$hook->public_id).'?token='.$secret);
        });
    }
}
