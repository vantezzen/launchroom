<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Something a source service uses that launchroom doesn't import
 * (docs/25 §3.6). Readers name it with one line of detail; the planner turns
 * it into a note, and the ones in {@see blocksImport()} keep the service out.
 */
enum UnsupportedFeature: string
{
    case Serverless = 'serverless';
    case EdgeFunction = 'edge_function';
    case Forms = 'forms';
    case HostNetwork = 'host_network';
    case Privileged = 'privileged';
    case Devices = 'devices';
    case DockerSocket = 'docker_socket';
    case Gpu = 'gpu';
    case BasicAuth = 'basic_auth';
    case Middleware = 'middleware';
    case CustomCertificate = 'custom_certificate';
    case PathRouting = 'path_routing';
    case HostCommand = 'host_command';
    /** Part of the old platform itself (its proxy, agents, watchtower). */
    case PlatformService = 'platform_service';
    /** Built from an upload or a local image: there is no source to build from again. */
    case NoSource = 'no_source';
    /** A feature of the platform itself the site uses (Functions next to a server, Identity, Blob): it stays behind. */
    case PlatformFeature = 'platform_feature';
    case Other = 'other';

    /** The service can't be imported at all. */
    public function blocksImport(): bool
    {
        return in_array($this, [self::Serverless, self::EdgeFunction, self::PlatformService, self::NoSource], true);
    }
}
