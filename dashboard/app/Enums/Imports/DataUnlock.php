<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What the user does at the source so a launchroom server can reach a
 * database for the copy (docs/25 §4.1), shown as steps on the
 * reach_database question.
 */
enum DataUnlock: string
{
    /** Dokploy: set an external port on the database. */
    case DokployExternalPort = 'dokploy_external_port';
    /** Coolify: turn on "Make it publicly available". */
    case CoolifyMakePublic = 'coolify_make_public';
    /** Railway: turn on Public Networking (a TCP proxy) for the database service. */
    case RailwayPublicNetworking = 'railway_public_networking';
}
