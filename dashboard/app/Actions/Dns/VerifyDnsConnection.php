<?php

declare(strict_types=1);

namespace App\Actions\Dns;

use App\Data\Dns\DnsZoneData;
use App\Exceptions\DecryptionFailed;
use App\Exceptions\DnsProviderFailed;
use App\Models\Dns\DnsConnection;
use App\Services\Crypto\SealedColumns;
use App\Services\Dns\Cloudflare\CloudflareDnsApi;
use Spatie\LaravelData\DataCollection;

/**
 * "Verify again" (D156): re-reads which zones the team's token can edit,
 * read-only, after the token's zones changed in Cloudflare. Returns the
 * error sentence, or null when the token works. The caller authorizes.
 */
final readonly class VerifyDnsConnection
{
    public function __construct(
        private CloudflareDnsApi $cloudflare,
        private SealedColumns $sealed,
    ) {}

    public function handle(DnsConnection $connection): ?string
    {
        try {
            $token = $this->sealed->reveal($connection, 'token') ?? throw DecryptionFailed::malformed();
            $zones = $this->cloudflare->zones($token);
            $error = $zones === [] ? 'The token works but can’t see any zone. Under Zone Resources, include the zones of your domains.' : null;
        } catch (DnsProviderFailed $failed) {
            $zones = null;
            $error = $failed->getMessage();
        } catch (DecryptionFailed) {
            $zones = null;
            $error = 'The token can’t be read. Connect Cloudflare again.';
        }

        $connection->last_error = $error;

        if ($zones !== null) {
            $connection->zones = new DataCollection(DnsZoneData::class, $zones);
        }

        if ($error === null) {
            $connection->verified_at = now();
        }

        $connection->save();

        return $error;
    }
}
