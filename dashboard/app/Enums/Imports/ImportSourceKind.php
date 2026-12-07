<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * A platform launchroom imports projects from (D134, docs/25 §2). Every kind
 * the design names is listed; App\Services\Imports\Readers\SourceReaderRegistry
 * says which ones have a reader (phase 1: Dokploy, Coolify, Railway).
 */
enum ImportSourceKind: string
{
    case Dokploy = 'dokploy';
    case Coolify = 'coolify';
    case Railway = 'railway';
    case Heroku = 'heroku';
    case Vercel = 'vercel';
    case Netlify = 'netlify';
    case Render = 'render';
    case Supabase = 'supabase';
    case Fly = 'fly';
    case CapRover = 'caprover';
    case Portainer = 'portainer';
    case DockerHost = 'docker_host';

    /** The platform's own name, used as the label of the import source ("Import from Dokploy"). */
    public function label(): string
    {
        return match ($this) {
            self::Dokploy => 'Dokploy',
            self::Coolify => 'Coolify',
            self::Railway => 'Railway',
            self::Heroku => 'Heroku',
            self::Vercel => 'Vercel',
            self::Netlify => 'Netlify',
            self::Render => 'Render',
            self::Supabase => 'Supabase',
            self::Fly => 'Fly.io',
            self::CapRover => 'CapRover',
            self::Portainer => 'Portainer',
            self::DockerHost => 'Docker host',
        };
    }

    /** Connected with a token (every platform but a Docker host, which is one of the team's own servers, D143). */
    public function connectsWithToken(): bool
    {
        return $this !== self::DockerHost;
    }

    /** A panel the user runs themselves: connecting needs its address. */
    public function selfHosted(): bool
    {
        return in_array($this, [self::Dokploy, self::Coolify, self::CapRover, self::Portainer], true);
    }
}
