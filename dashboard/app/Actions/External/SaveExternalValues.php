<?php

declare(strict_types=1);

namespace App\Actions\External;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\External\ExternalCheckData;
use App\Data\Services\ExternalSource;
use App\Enums\AuditAction;
use App\Enums\VariableType;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Variable;
use App\Services\External\ExternalServiceCheck;
use App\Services\External\ExternalValues;
use App\Support\Audit\AuditNames;
use App\Support\External\ExternalPresetVariables;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Saves an external service's values in one environment (D159): checks
 * the fields, derives the rows (SMTP parts, a URL's parts), runs the
 * read-only check and stores the rows as variables of the service
 * (staged: apps get them with their next deploy) with the check's
 * outcome as the node's status. A failed check doesn't refuse the save:
 * the status says what the provider answered. A secret left empty keeps
 * its stored value, except at another server or for another login, and a
 * value stored as a secret stays one. The audit names fields, never values.
 */
final readonly class SaveExternalValues
{
    public function __construct(
        private ExternalPresetVariables $presets,
        private ExternalValues $values,
        private ExternalServiceCheck $check,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, string>  $input  field key => value
     */
    public function handle(ServiceInstance $instance, #[SensitiveParameter] array $input, ?User $user, AuditActor $actor): ExternalCheckData
    {
        $instance->loadMissing(['service', 'environment']);
        $source = $instance->service->source;

        if (! $source instanceof ExternalSource) {
            throw DomainRuleViolation::on('values', 'Only external services hold values like these.');
        }

        if ($instance->removed_at !== null) {
            throw DomainRuleViolation::on('values', 'This service is being removed from the environment.');
        }

        $current = $this->values->current($instance);
        $stored = $this->values->stored($instance);
        $secret = array_keys(array_filter($stored, static fn (Variable $row): bool => $row->type === VariableType::Secret));
        $merged = [];
        $changed = [];
        $kept = [];

        foreach (ExternalPresetVariables::fields($source) as $field) {
            $given = trim($input[$field->key] ?? '');
            $keep = $given === '' && ($field->secret || in_array($field->key, $secret, true));
            $merged[$field->key] = $keep ? ($current[$field->key] ?? '') : $given;

            if ($keep && $merged[$field->key] !== '') {
                $kept[$field->key] = $stored[$field->key];
            }

            if (! $keep && $given !== ($current[$field->key] ?? null)) {
                $changed[] = $field->key;
            }
        }

        $rows = $this->presets->rows($source, $merged, $secret);
        $values = array_map(static fn (array $row): string => $row[0], $rows);

        if (isset($kept['SMTP_PASSWORD']) && ! ExternalPresetVariables::isOwnHost($source, $values['SMTP_HOST'])
            && array_any(['SMTP_HOST', 'SMTP_PORT', 'SMTP_USERNAME'], static fn (string $key): bool => strtolower($values[$key]) !== strtolower($current[$key] ?? ''))) {
            throw DomainRuleViolation::on('SMTP_PASSWORD', 'Enter the password again. The stored one is only used with the host, port and username it was saved for.');
        }

        $check = $this->check->check(
            $source,
            $values,
            ExternalServiceCheck::mayUse($user, array_intersect_key($kept, array_flip(ExternalServiceCheck::LOGIN))),
            ($rows['SMTP_HOST'][1] ?? null) === VariableType::Secret,
        );

        DB::transaction(function () use ($instance, $rows, $check, $user): void {
            $this->values->write($instance, $rows, $user);
            $instance->forceFill(['external_check' => $check])->save();
        });

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceExternalValuesSaved,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: [...AuditNames::instance($instance), 'preset' => $source->preset, 'fields' => $changed, 'check' => $check->state->value],
        ));
        CanvasChanged::forProject($instance->service->project_id);

        return $check;
    }
}
