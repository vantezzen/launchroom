<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\Pages\ImportSourceOptionData;
use App\Enums\Imports\ImportSourceGroup;
use App\Enums\Imports\ImportSourceKind;

/**
 * What the Source and Connect steps say about each platform (docs/25
 * §8.1): one line of what comes across, where the token is, and the
 * read-only rows of what launchroom does with it. Platform names appear
 * only as the labels of the source.
 */
final class SourceGuide
{
    public static function option(ImportSourceKind $kind, bool $available): ImportSourceOptionData
    {
        [$summary, $tokenLabel, $tokenWhere, $scopes] = match ($kind) {
            ImportSourceKind::Dokploy => [
                'Projects, apps, Compose stacks, databases with their data, variables, domains and scheduled jobs.',
                'API key',
                'Settings → Profile → API/CLI → Generate API key (an owner or admin account)',
                ['Read projects, applications, Compose stacks and databases', 'Read variables and their values', 'Read domains, mounts and scheduled jobs', 'Read where backups are stored, to copy the newest dump'],
            ],
            ImportSourceKind::Coolify => [
                'Projects, applications, services, databases with their data, variables, domains and scheduled tasks.',
                'API token',
                'Keys & Tokens → API tokens, with the read and read:sensitive permissions',
                ['Read projects, environments, applications and services', 'Read databases and their connection details', 'Read variables and their values (read:sensitive)', 'Read domains and scheduled tasks'],
            ],
            ImportSourceKind::Railway => [
                'Projects, services, databases with their data, variables with their references, domains and cron schedules.',
                'Account or team token',
                'Account Settings → Tokens → Create token (an account token, or a team token for one team)',
                ['Read projects, environments and services', 'Read variables, keeping references between services', 'Read domains, volumes and cron schedules', 'Read database connection details for the copy'],
            ],
            default => [
                'Coming in a later release.',
                'Token',
                '',
                [],
            ],
        };

        return new ImportSourceOptionData(
            kind: $kind,
            label: $kind->label(),
            group: ImportSourceGroup::of($kind),
            available: $available,
            summary: $summary,
            needsBaseUrl: $kind->selfHosted(),
            baseUrlPlaceholder: $kind->selfHosted() ? 'https://'.strtolower($kind->label()).'.example.com' : null,
            tokenLabel: $tokenLabel,
            tokenWhere: $tokenWhere,
            scopes: $scopes,
            readOnly: "launchroom only reads from {$kind->label()}. Nothing there is changed.",
            prerequisite: $kind === ImportSourceKind::Coolify ? 'Turn on API access in Coolify first: Settings, Advanced, API access.' : null,
        );
    }

    /** Where the done screen says to revoke the token (and, for Coolify, turn the API off again). */
    public static function revokeHint(ImportSourceKind $kind): string
    {
        return match ($kind) {
            ImportSourceKind::Dokploy => 'Delete the API key in Dokploy: Settings → Profile → API/CLI.',
            ImportSourceKind::Coolify => 'Delete the API token in Coolify (Keys & Tokens) and turn API Access off again if you turned it on for this.',
            ImportSourceKind::Railway => 'Delete the token in Railway: Account Settings → Tokens.',
            default => "Revoke the token at {$kind->label()}.",
        };
    }
}
