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
    /** Vercel, Netlify: the connection string is a secret variable, which the platform never hands out. */
    case SecretConnectionString = 'secret_connection_string';
    /** Netlify Database: the token can't read the owner connection string. */
    case NetlifyDatabaseOwner = 'netlify_database_owner';
    /**
     * Heroku: a database in a Private Space or Shield isn't reachable from
     * outside; the user captures a backup with the Heroku CLI
     * (`heroku pg:backups:capture`, then `heroku pg:backups:download`) and
     * uploads it. Heroku documents no API for backups.
     */
    case HerokuPgBackups = 'heroku_pg_backups';
    /** Render: add the launchroom server's IP to the database's Access Control (IP allow list). */
    case RenderIpAllowList = 'render_ip_allow_list';
    /** CapRover: map the database's port to a port of the server (App Configs, Port Mapping). */
    case CapRoverPortMapping = 'caprover_port_mapping';
    /** Portainer: publish the database container's port on the Docker host. */
    case PortainerPublishPort = 'portainer_publish_port';
    /**
     * Fly.io: the database lives on the organization's private network; the
     * user opens it with `fly mpg proxy` (Managed Postgres) or `fly proxy`
     * (Fly Postgres apps), dumps it and uploads the file.
     */
    case FlyProxy = 'fly_proxy';
    /** Supabase: add the launchroom servers' IPv4 addresses under Database Settings, Network Restrictions. */
    case SupabaseNetworkRestrictions = 'supabase_network_restrictions';
    /**
     * A Docker host (D143): the database is a container on one of the team's
     * servers that launchroom's apps can't reach; the user dumps it on the
     * server and uploads the file.
     */
    case DockerHostDump = 'docker_host_dump';

    /**
     * Whether reading the source again (Check again) can ever find the
     * database reachable after the user's step. Fly.io's private network
     * and a Docker host's containers are never opened to launchroom: the
     * step ends in a dump to upload, so Check again isn't offered.
     */
    public function canRecheck(): bool
    {
        return match ($this) {
            self::FlyProxy, self::DockerHostDump => false,
            default => true,
        };
    }
}
