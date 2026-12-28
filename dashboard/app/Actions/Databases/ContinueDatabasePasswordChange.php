<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\Databases\DatabasePasswordStatus;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Databases\AdvanceDatabasePasswordsJob;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\ServiceInstance;
use App\Services\Databases\PasswordVault;
use App\Services\Databases\RunPasswords;
use App\Support\Audit\AuditNames;
use Illuminate\Support\Facades\DB;

/**
 * Goes on with a password change that stopped at a failed step (D180):
 * tries again, or turns around to the old password. Both start with the
 * engine and skip what is done already.
 */
final readonly class ContinueDatabasePasswordChange
{
    public function __construct(
        private PasswordVault $vault,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, bool $putBack, AuditActor $actor): void
    {
        DB::transaction(function () use ($instance, $putBack, $actor): void {
            $run = DatabasePasswordRun::query()
                ->where('service_instance_id', $instance->id)
                ->where('status', DatabasePasswordStatus::Attention->value)
                ->lockForUpdate()
                ->first();

            if (! $run instanceof DatabasePasswordRun) {
                throw DomainRuleViolation::conflict('No password change of this database is waiting for you.');
            }

            if ($putBack) {
                $passwords = $this->vault->open($run);

                if ($run->restoring || ! $passwords instanceof RunPasswords) {
                    throw DomainRuleViolation::conflict('The old password is already being put back.');
                }

                $this->vault->store($run, $passwords->turned());
                $run->forceFill(['restoring' => true]);
            }

            $run->restartSteps();
            $run->transitionTo(DatabasePasswordStatus::Changing);
            $instance->loadMissing('service');
            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DatabasePasswordChangeContinued,
                actor: $actor,
                teamId: $run->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: [...AuditNames::instance($instance), 'run' => $run->public_id, 'put_back' => $putBack],
            ));
            dispatch(new AdvanceDatabasePasswordsJob);
        });
    }
}
