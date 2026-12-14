<?php

declare(strict_types=1);

namespace App\Actions\Dns;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Models\Dns\DnsConnection;
use Illuminate\Support\Facades\DB;

/**
 * Removes the team's DNS connection (D156). Records launchroom wrote stay at
 * the provider; the token itself stays valid in Cloudflare until it is
 * deleted there. The caller authorizes.
 */
final readonly class RemoveDnsConnection
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(DnsConnection $connection, AuditActor $actor): void
    {
        DB::transaction(function () use ($connection, $actor): void {
            $connection->delete();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DnsConnectionRemoved,
                actor: $actor,
                teamId: $connection->team_id,
                subjectType: 'dns_connection',
                subjectId: $connection->public_id,
                meta: ['provider' => $connection->provider->value],
            ));
        });
    }
}
