<?php

declare(strict_types=1);

namespace App\Enums\Builds;

/**
 * Why a static site build keeps its container (BuildSummary.staticKept, D149).
 */
enum StaticKept: string
{
    case Caddyfile = 'own-caddyfile';
    case Workspace = 'workspace';
    case StartCommand = 'start-command';
    case TurnedOff = 'turned-off';
    case UnknownServer = 'unknown-server';

    /** The line Settings → Build shows. */
    public function sentence(): string
    {
        return match ($this) {
            self::Caddyfile => 'Runs as a container because the repository has its own Caddyfile.',
            self::Workspace => 'Runs as a container because it builds in a monorepo workspace.',
            self::StartCommand => 'Runs as a container because it has a start command.',
            self::TurnedOff => 'Runs as a container because Run as a container is on.',
            self::UnknownServer => 'Runs as a container because launchroom couldn’t read its static server’s setup.',
        };
    }
}
