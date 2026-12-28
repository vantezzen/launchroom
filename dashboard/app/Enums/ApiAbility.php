<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an API token may do (docs/16 §1.2). The single list: routes declare
 * one (RequireTokenAbility) and {@see self::grants()} narrows the owner's
 * role inside User::hasTeamPermission(), so a token never exceeds its owner
 * and never reaches a permission no ability maps to (servers, members, team,
 * exposure; backups only through the opt-in `data:transfer` on the transfer
 * endpoints; exec only through the opt-in `run` on the command endpoints,
 * D105, and never a console or SSH; image changes only through `update` on
 * the app-update endpoint, D106; imports from other platforms only through
 * `projects:import` on the import endpoints, D134). Values are stored on
 * tokens: never rename one.
 */
enum ApiAbility: string
{
    case Read = 'read';
    case Deploy = 'deploy';
    case EnvRead = 'env:read';
    case EnvWrite = 'env:write';
    case SecretsRead = 'secrets:read';
    case DomainsWrite = 'domains:write';
    case DataTransfer = 'data:transfer';
    case Run = 'run';
    case Fix = 'fix';
    case Update = 'update';
    case ProjectsImport = 'projects:import';
    case DatabasesConnect = 'databases:connect';

    /**
     * The team permission this ability lets a token exercise (∩ the role),
     * or null for abilities that only gate API routes (env:read).
     */
    public function grants(): ?Permission
    {
        return match ($this) {
            self::Read => Permission::View,
            self::Deploy => Permission::Deploy,
            self::EnvRead => null,
            self::EnvWrite => Permission::WriteVariables,
            self::SecretsRead => Permission::RevealSecrets,
            // Only the domain endpoints are routed with it (docs/16 §1.2).
            self::DomainsWrite => Permission::ManageProjects,
            // Only the transfer, import and export endpoints are routed with it (docs/14 §12.7).
            self::DataTransfer => Permission::ManageBackups,
            // Only the command endpoints are routed with it; consoles and SSH refuse tokens (D105).
            self::Run => Permission::ExecContainers,
            // Only the failure-fix endpoint is routed with it, next to `deploy` (D111).
            self::Fix => Permission::ManageProjects,
            // Only the app-update endpoint is routed with it, next to `deploy` (D106).
            self::Update => Permission::ManageProjects,
            // Only the import endpoints are routed with it (D134, docs/25 §6.6).
            self::ProjectsImport => Permission::ImportProjects,
            // Only the database access endpoints ask for it (D182, docs/09 R39); see allows().
            self::DatabasesConnect => Permission::QueryDatabases,
        };
    }

    /**
     * Every permission this ability lets a token exercise: reading secrets
     * covers the narrower grant for non-production too (D182).
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $permission = $this->grants();

        return match (true) {
            ! $permission instanceof Permission => [],
            $permission === Permission::RevealSecrets => [$permission, Permission::RevealNonProductionSecrets],
            default => [$permission],
        };
    }

    /**
     * Whether tokens of $client may have this ability at all: opening a
     * database is for a person's own tokens, never for CI or an AI app
     * (docs/09 R39).
     */
    public function heldBy(ApiTokenClient $client): bool
    {
        return $this !== self::DatabasesConnect || in_array($client, [ApiTokenClient::Dashboard, ApiTokenClient::Cli], true);
    }

    /**
     * Only ever chosen by name: Full access leaves it out, and a token with
     * full access has it when it was ticked next to it (docs/09 R39).
     */
    public function chosenByName(): bool
    {
        return $this === self::DatabasesConnect;
    }

    /**
     * Whether $abilities reach $permission in a permission check. Never the
     * Data tab's: `databases:connect` counts in RemoteAccessPolicy::connect()
     * only.
     *
     * @param  list<string>  $abilities
     */
    public static function allows(array $abilities, Permission $permission): bool
    {
        return array_any(self::cases(), fn (ApiAbility $ability): bool => $ability !== self::DatabasesConnect && in_array($permission, $ability->permissions(), true) && in_array($ability->value, $abilities, true));
    }

    public function label(): string
    {
        return match ($this) {
            self::Read => 'Read',
            self::Deploy => 'Deploy',
            self::EnvRead => 'Read variables',
            self::EnvWrite => 'Change variables',
            self::SecretsRead => 'Read secret values',
            self::DomainsWrite => 'Manage domains',
            self::DataTransfer => 'Import and export data',
            self::Run => 'Run commands',
            self::Fix => 'Apply suggested fixes',
            self::Update => 'Update apps',
            self::ProjectsImport => 'Import projects',
            self::DatabasesConnect => 'Connect to databases',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Read => 'See projects, services, deployments, logs and servers.',
            self::Deploy => 'Deploy, redeploy, roll back and cancel deployments.',
            self::EnvRead => 'See variable names and config values, and pull them without secrets.',
            self::EnvWrite => 'Add, change and remove variables (staged until you deploy).',
            self::SecretsRead => 'Read secret values, for env pull and run. Every read is audited.',
            self::DomainsWrite => 'Add and remove custom domains.',
            self::DataTransfer => 'Import dumps and archives, download database and volume data. Every transfer is audited.',
            self::Run => 'Run one-off commands in a service\'s live version, like migrations. Every run is audited.',
            self::Fix => 'Apply the fix launchroom suggests for a failed deployment, like the port the app listens on, and redeploy. Needs Deploy too.',
            self::Update => 'Update image services to a newer release launchroom found, after a backup of their data. Needs Deploy too.',
            self::ProjectsImport => 'Connect another platform and import its projects, databases and domains. Tokens you send are sealed and never shown again.',
            self::DatabasesConnect => 'Open databases outside production for launchroom run on your computer. Whoever has the token can read and change their rows until you revoke it.',
        };
    }

    public function alwaysGranted(): bool
    {
        return $this === self::Read;
    }

    /**
     * The defaults offered for new tokens and CLI sign-ins.
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return [self::Read, self::Deploy, self::EnvRead, self::EnvWrite, self::Fix];
    }

    /**
     * What an AI agent needs for the whole deploy → diagnose → fix loop
     * (docs/16 §7.6): the MCP server's OAuth scopes and the AI agents card.
     *
     * @return list<self>
     */
    public static function forAiAgents(): array
    {
        return [self::Read, self::Deploy, self::Fix, self::EnvRead, self::EnvWrite, self::Run];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $ability): string => $ability->value, self::cases());
    }
}
