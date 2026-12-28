<?php

declare(strict_types=1);

namespace App\Actions\Mail;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\External\ExternalFieldData;
use App\Data\Mail\SaveMailSettingsData;
use App\Enums\AuditAction;
use App\Enums\External\ExternalCheckState;
use App\Enums\Mail\MailProvider;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DecryptionFailed;
use App\Exceptions\DomainRuleViolation;
use App\Models\Mail\MailSettings;
use App\Models\User;
use App\Services\Alerts\FallbackWatchdog;
use App\Services\Crypto\SealedColumns;
use App\Services\External\ExternalServiceCheck;
use App\Services\Mail\InstanceMail;
use App\Support\External\ExternalPresetVariables;
use Illuminate\Support\Facades\DB;

/**
 * Saves Settings → Email (D175). The provider's read-only check runs first
 * (D159, nothing is sent): values it refuses aren't saved, so a working
 * setup is never replaced by a broken one. Audited without values.
 */
final readonly class SaveMailSettings
{
    public function __construct(
        private InstanceMail $mail,
        private SealedColumns $sealed,
        private ExternalServiceCheck $check,
        private FallbackWatchdog $watchdog,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(SaveMailSettingsData $data, User $user, AuditActor $actor): MailSettings
    {
        $current = MailSettings::active();
        $values = $this->values($data, $current);

        try {
            $rows = $this->mail->rows($data->provider, [...$values, ExternalPresetVariables::FROM => $data->fromAddress]);
        } catch (DomainRuleViolation $e) {
            throw DomainRuleViolation::on($e->field === ExternalPresetVariables::FROM ? 'fromAddress' : "values.{$e->field}", $e->getMessage());
        }

        $check = $this->check->check($data->provider->source(), $rows);

        if ($check->state === ExternalCheckState::Failed) {
            throw DomainRuleViolation::on('provider', $check->message);
        }

        $settings = DB::transaction(function () use ($data, $values, $check, $user, $actor): MailSettings {
            $settings = MailSettings::query()->lockForUpdate()->find(MailSettings::ID) ?? new MailSettings()->forceFill(['id' => MailSettings::ID]);
            $secretKeys = $this->secretKeys($data->provider);

            // The provider is part of the seal, so it is set before sealing.
            $settings->forceFill([
                'provider' => $data->provider,
                'settings' => array_diff_key($values, array_flip($secretKeys)),
                'from_address' => $data->fromAddress,
                'from_name' => $data->fromName,
                'last_check' => $check,
                'updated_by' => $user->id,
            ]);
            $this->sealed->sealJson($settings, 'secrets', array_intersect_key($values, array_flip($secretKeys)), $this->sealed->newKey($settings));
            $settings->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::EmailSettingsUpdated,
                actor: $actor,
                subjectType: 'mail_settings',
                subjectId: $data->provider->value,
                meta: ['provider' => $data->provider->value, 'from' => $data->fromAddress],
            ));

            return $settings;
        });

        // An email fallback channel carries the login to the servers (D90).
        NodeStateInvalidated::servers($this->watchdog->servers());

        return $settings;
    }

    /**
     * The entered fields, with the stored secret where one was left empty.
     * A stored SMTP password is only used with the host, port and username it
     * was saved for, as in SaveExternalValues (docs/09 R9).
     *
     * @return array<string, string>
     */
    private function values(SaveMailSettingsData $data, ?MailSettings $current): array
    {
        $values = [];
        $secretKeys = $this->secretKeys($data->provider);
        $stored = null;

        foreach ($this->fields($data->provider) as $field) {
            $value = trim($data->values[$field->key] ?? '');

            if ($value === '' && in_array($field->key, $secretKeys, true) && $current?->provider === $data->provider) {
                $stored ??= $this->stored($current);
                $value = $stored[$field->key] ?? '';

                if ($value !== '' && $data->provider === MailProvider::Smtp && $this->otherLogin($data, $stored)) {
                    throw DomainRuleViolation::on("values.{$field->key}", 'Enter the password again. The stored one is only used with the host, port and username it was saved for.');
                }
            }

            $values[$field->key] = $value;
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $stored
     */
    private function otherLogin(SaveMailSettingsData $data, array $stored): bool
    {
        return array_any(
            ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USERNAME'],
            static fn (string $key): bool => strtolower(trim($data->values[$key] ?? '')) !== strtolower($stored[$key] ?? ''),
        );
    }

    /**
     * @return array<string, string>
     */
    private function stored(MailSettings $settings): array
    {
        try {
            return $this->mail->values($settings);
        } catch (DecryptionFailed) {
            // The field then counts as empty and the preset asks for it.
            return [];
        }
    }

    /**
     * @return list<ExternalFieldData>
     */
    private function fields(MailProvider $provider): array
    {
        return array_values(array_filter(ExternalPresetVariables::fields($provider->source()), static fn (ExternalFieldData $field): bool => $field->key !== ExternalPresetVariables::FROM));
    }

    /**
     * @return list<string>
     */
    private function secretKeys(MailProvider $provider): array
    {
        return array_values(array_map(
            static fn (ExternalFieldData $field): string => $field->key,
            array_filter($this->fields($provider), static fn (ExternalFieldData $field): bool => $field->secret),
        ));
    }
}
