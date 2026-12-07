<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Portainer;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;

/**
 * Reads a Portainer instance (docs/25 §2.4, research 03 §4): its Docker
 * environments, the stacks it deployed (their Compose file and
 * environment, through the Compose import) and the containers outside a
 * stack, listed and inspected through Portainer's Docker proxy. Portainer
 * has no databases, domains or crons of its own: a container running a
 * database image is a database, domains come from the proxy labels the
 * user set (Traefik, caddy-docker-proxy, nginx-proxy).
 *
 * The token must be an administrator's: a standard user's token only
 * sees what is shared with that user.
 */
final readonly class PortainerReader implements SourceReader
{
    /** Portainer's user role for administrators (`portainer.UserRole`). */
    private const int ADMINISTRATOR = 1;

    public function __construct(
        private PortainerApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Portainer;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $status = $this->api->get($connection, '/system/status', verified: false) ?? [];

        if (V::string($status, 'Version') === null) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like Portainer’s API. Enter the address you open Portainer at.');
        }

        $me = $this->api->get($connection, '/users/me', verified: false) ?? [];
        $admin = V::int($me, 'Role') === self::ADMINISTRATOR;

        return new SourceAccount(
            name: V::string($me, 'Username') ?? 'Portainer',
            scopes: [$admin ? 'administrator' : 'standard user'],
            missing: $admin ? [] : [PortainerApi::administrator()],
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $me = $this->api->get($connection, '/users/me') ?? [];

        if (V::int($me, 'Role') !== self::ADMINISTRATOR) {
            throw SourceReaderFailed::missingScopes('This Portainer token belongs to a standard user, who only sees part of the instance.', [PortainerApi::administrator()]);
        }

        return DiscoveryResult::complete(new PortainerDiscovery($this->api, $connection, $values, $progress)->run(V::string($me, 'Username') ?? 'Portainer'));
    }
}
