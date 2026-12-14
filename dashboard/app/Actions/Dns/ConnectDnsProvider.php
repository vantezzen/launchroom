<?php

declare(strict_types=1);

namespace App\Actions\Dns;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Dns\DnsConnectionInput;
use App\Data\Dns\DnsZoneData;
use App\Enums\AuditAction;
use App\Enums\DnsProvider;
use App\Exceptions\DecryptionFailed;
use App\Exceptions\DnsProviderFailed;
use App\Exceptions\DomainRuleViolation;
use App\Models\Dns\DnsConnection;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Services\Crypto\SealedColumns;
use App\Services\Dns\Cloudflare\CloudflareDnsApi;
use App\Services\Ingress\DnsCredentials;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Spatie\LaravelData\DataCollection;

/**
 * Connects Cloudflare for Set up DNS (D156, docs/05 §5.1), or replaces the
 * team's token. The token is checked read-only first (accepted, lists the
 * zones it can edit) and saved only when that works; it is envelope
 * encrypted (docs/09 R13) and never shown again. An instance owner may copy
 * the instance's certificate token (D47) instead of pasting one. The audit
 * entry names the zones, never the token. The caller authorizes.
 */
final readonly class ConnectDnsProvider
{
    public function __construct(
        private CloudflareDnsApi $cloudflare,
        private SealedColumns $sealed,
        private DnsCredentials $certificateCredentials,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(Team $team, DnsConnectionInput $input, User $user, AuditActor $actor): DnsConnection
    {
        $token = $this->token($input, $user);

        try {
            $zones = $this->cloudflare->zones($token);
        } catch (DnsProviderFailed $failed) {
            throw DomainRuleViolation::on('token', $failed->getMessage());
        }

        if ($zones === []) {
            throw DomainRuleViolation::on('token', 'The token works but can’t see any zone. Under Zone Resources, include the zones of your domains.');
        }

        return DB::transaction(function () use ($team, $user, $actor, $token, $zones): DnsConnection {
            $connection = DnsConnection::query()
                ->where('team_id', $team->id)
                ->where('provider', DnsProvider::Cloudflare->value)
                ->lockForUpdate()
                ->first();
            $creating = ! $connection instanceof DnsConnection;
            $connection ??= new DnsConnection(['team_id' => $team->id, 'provider' => DnsProvider::Cloudflare, 'created_by' => $user->id]);

            if ($creating) {
                $connection->public_id = PublicId::generate(DnsConnection::publicIdPrefix());
            }

            $this->sealed->seal($connection, 'token', $token, $this->sealed->newKey($connection));
            $connection->forceFill([
                'zones' => new DataCollection(DnsZoneData::class, $zones),
                'verified_at' => now(),
                'last_error' => null,
            ])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::DnsConnectionSaved,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'dns_connection',
                subjectId: $connection->public_id,
                meta: [
                    'provider' => DnsProvider::Cloudflare->value,
                    'zones' => array_map(static fn (DnsZoneData $zone): string => $zone->name, array_slice($zones, 0, 50)),
                    'replaced' => ! $creating,
                ],
            ));

            return $connection;
        });
    }

    /**
     * @throws DomainRuleViolation
     */
    private function token(#[SensitiveParameter] DnsConnectionInput $input, User $user): string
    {
        if ($input->useCertificateToken) {
            if (! $user->is_instance_owner || InstanceSettings::current()->dns_provider !== DnsProvider::Cloudflare) {
                throw DomainRuleViolation::on('token', 'Only an instance owner can use the certificate token, and only when it is a Cloudflare token.');
            }

            try {
                $token = $this->certificateCredentials->for(DnsProvider::Cloudflare)['token'] ?? null;
            } catch (DecryptionFailed) {
                $token = null;
            }

            if (! is_string($token) || $token === '') {
                throw DomainRuleViolation::on('token', 'The certificate token can’t be read. Paste a token instead.');
            }

            return $token;
        }

        $token = trim((string) $input->token);

        if ($token === '' || preg_match('/^[\x21-\x7E]{20,512}$/D', $token) !== 1) {
            throw DomainRuleViolation::on('token', 'Paste the API token Cloudflare showed after you created it.');
        }

        return $token;
    }
}
