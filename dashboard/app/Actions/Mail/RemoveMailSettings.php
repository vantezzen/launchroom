<?php

declare(strict_types=1);

namespace App\Actions\Mail;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Events\NodeStateInvalidated;
use App\Models\Mail\MailSettings;
use App\Services\Alerts\FallbackWatchdog;
use Illuminate\Support\Facades\DB;

/**
 * Removes Settings → Email with its sealed keys (D175); the `MAIL_*` values
 * in `.env` apply again.
 */
final readonly class RemoveMailSettings
{
    public function __construct(
        private FallbackWatchdog $watchdog,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(AuditActor $actor): void
    {
        DB::transaction(function () use ($actor): void {
            $settings = MailSettings::query()->lockForUpdate()->find(MailSettings::ID);

            if (! $settings instanceof MailSettings) {
                return;
            }

            $settings->delete();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::EmailSettingsRemoved,
                actor: $actor,
                subjectType: 'mail_settings',
                subjectId: $settings->provider->value,
                meta: ['provider' => $settings->provider->value],
            ));
        });

        NodeStateInvalidated::servers($this->watchdog->servers());
    }
}
