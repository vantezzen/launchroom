<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Broadcasting\ServiceActivityTopic;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\Broadcasts\ServiceActivityChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Databases\AdvanceDatabasePasswordsJob;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Databases\DatabasePasswords;
use App\Services\Databases\PasswordEnv;
use App\Services\Databases\PasswordUse;
use App\Services\Databases\PasswordUsers;
use App\Services\Databases\PasswordVault;
use App\Services\Databases\RunPasswords;
use App\Support\Audit\AuditNames;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Variables\GeneratedValues;
use Illuminate\Support\Facades\DB;

/**
 * Starts changing a managed database's password (D180, docs/14 §20): a
 * generated one is stored with the run, then {@see AdvanceDatabasePasswords}
 * sets it in the engine and the variable and restarts what uses it.
 */
final readonly class StartDatabasePasswordChange
{
    private const int LENGTH = 32;

    public function __construct(
        private DatabasePasswords $passwords,
        private PasswordEnv $env,
        private PasswordUsers $users,
        private PasswordVault $vault,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, User $user, AuditActor $actor): DatabasePasswordRun
    {
        return DB::transaction(function () use ($instance, $user, $actor): DatabasePasswordRun {
            $instance = ServiceInstance::query()->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->passwords->refusal($instance);

            if ($refusal instanceof Refusal) {
                throw $refusal->violation();
            }

            $source = $instance->databaseSource();
            $current = $this->env->applied($instance);

            if ($source === null || $current === null) {
                throw DomainRuleViolation::conflict('The database has no password to change.');
            }

            $run = new DatabasePasswordRun;
            $run->forceFill([
                'public_id' => PublicId::generate(DatabasePasswordRun::publicIdPrefix()),
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'engine' => $source->engine,
                'services' => array_map(static fn (PasswordUse $use): array => ['instance' => $use->instance->id, 'deployment' => null], $this->users->restarts($instance)),
                'actor_id' => $user->id,
            ]);
            $run->setRelation('serviceInstance', $instance);
            $this->vault->store($run, new RunPasswords(target: GeneratedValues::alphanumeric(self::LENGTH), other: $current));
            $run->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabasePasswordChangeStarted,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: [...AuditNames::instance($instance), 'run' => $run->public_id],
            ));
            ServiceActivityChanged::about($instance, ServiceActivityTopic::Passwords);
            dispatch(new AdvanceDatabasePasswordsJob);

            return $run;
        });
    }
}
