<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\ImportPlan;
use App\Data\Imports\Pages\ImportCutoverHintData;
use App\Data\Imports\Pages\ImportSourceOptionData;
use App\Enums\Imports\ImportSourceGroup;
use App\Enums\Imports\ImportSourceKind;

/**
 * What the Source and Connect steps say about each platform (docs/25
 * §6.3): one line of what comes across, where the token is, and the
 * read-only rows of what launchroom does with it. Platform names appear
 * only as the labels of the source. The API and the CLI show the same
 * copy (`GET /import-platforms`).
 */
final class SourceGuide
{
    public static function option(ImportSourceKind $kind, bool $available): ImportSourceOptionData
    {
        $guide = self::guide($kind);

        return new ImportSourceOptionData(
            kind: $kind,
            label: $kind->label(),
            group: ImportSourceGroup::of($kind),
            available: $available,
            summary: $guide['summary'],
            needsBaseUrl: $kind->selfHosted(),
            baseUrlPlaceholder: $kind->selfHosted() ? 'https://'.strtolower($kind->label()).'.example.com' : null,
            tokenLabel: $guide['token'],
            tokenWhere: $guide['where'],
            scopes: $guide['scopes'],
            readOnly: "launchroom only reads from {$kind->label()}. Nothing there is changed.",
            prerequisite: $kind === ImportSourceKind::Coolify ? 'Turn on API access in Coolify first: Settings, Advanced, API access.' : null,
            tokenNote: $guide['note'] ?? null,
            tokenCommand: $guide['command'] ?? null,
            scopeLabel: $guide['scope'][0] ?? null,
            scopeHint: $guide['scope'][1] ?? null,
            scopePlaceholder: $guide['scope'][2] ?? null,
            docs: in_array($kind, [ImportSourceKind::Dokploy, ImportSourceKind::Coolify, ImportSourceKind::Railway, ImportSourceKind::Heroku, ImportSourceKind::Vercel, ImportSourceKind::Netlify, ImportSourceKind::Render, ImportSourceKind::Supabase, ImportSourceKind::Fly, ImportSourceKind::CapRover, ImportSourceKind::Portainer, ImportSourceKind::DockerHost], true)
                ? 'migrate/from-another-platform#'.$kind->value
                : 'migrate/from-another-platform',
            codeLabel: $kind === ImportSourceKind::CapRover ? 'Two-factor code' : null,
            codeHint: $kind === ImportSourceKind::CapRover ? 'Only when two-factor authentication is on in CapRover. Used for the one sign-in, never stored.' : null,
        );
    }

    /** Where the done screen says to revoke the token (and, for Coolify, turn the API off again). */
    public static function revokeHint(ImportSourceKind $kind): string
    {
        return match ($kind) {
            ImportSourceKind::Dokploy => 'Delete the API key in Dokploy: Settings → Profile → API/CLI.',
            ImportSourceKind::Coolify => 'Delete the API token in Coolify (Keys & Tokens) and turn API Access off again if you turned it on for this.',
            ImportSourceKind::Railway => 'Delete the token in Railway: Account Settings → Tokens.',
            ImportSourceKind::Heroku => 'Revoke the authorization at Heroku: Account Settings → Applications → Authorizations, or heroku authorizations:revoke <id>.',
            ImportSourceKind::Vercel => 'Delete the token in Vercel: Account Settings → Tokens.',
            ImportSourceKind::Netlify => 'Delete the token in Netlify: User settings → Applications → Personal access tokens.',
            ImportSourceKind::Render => 'Delete the API key in Render: Account Settings → API Keys.',
            ImportSourceKind::Supabase => 'Delete the token at Supabase: Account → Access Tokens. The temporary database logins expire on their own.',
            ImportSourceKind::Fly => 'Revoke the token at Fly.io: fly tokens list, then fly tokens revoke <id>.',
            ImportSourceKind::CapRover => 'launchroom keeps only CapRover’s session, which ends on its own after 20 days. Change the dashboard password in CapRover to end it now.',
            ImportSourceKind::Portainer => 'Delete the access token in Portainer: My account → Access tokens.',
            ImportSourceKind::DockerHost => 'Turn reading off on the server: sudo ./launchroom host-inspection off (it also ends by itself).',
        };
    }

    /**
     * What to do at the source before the last copy of the data (the
     * cutover, docs/25 §6.5), with the imported apps' names filled in.
     *
     * @return list<ImportCutoverHintData>
     */
    public static function cutoverHints(ImportSourceKind $kind, ImportPlan $plan): array
    {
        if ($kind !== ImportSourceKind::Heroku) {
            return [];
        }

        // Heroku refs: `<app id>/<process type>` in production (staging twins carry `@<app id>`).
        $apps = [];
        $workers = [];

        foreach ($plan->services as $service) {
            if (! $service->status->isImported() || preg_match('#^([^/@]+)/([A-Za-z0-9_-]+)$#', $service->ref, $m) !== 1) {
                continue;
            }

            if ($m[2] === 'web') {
                $apps[$m[1]] = $service->name;
            } else {
                $workers[$m[1]][] = $m[2];
            }
        }

        if ($apps === []) {
            return [new ImportCutoverHintData('Before Copy latest data, turn on maintenance mode at Heroku so nothing writes to the old database, and scale its workers to 0.', ['heroku maintenance:on --app <app>', 'heroku ps:scale worker=0 --app <app>'])];
        }

        $commands = [];

        foreach ($apps as $id => $name) {
            $commands[] = "heroku maintenance:on --app {$name}";

            if (isset($workers[$id])) {
                $commands[] = 'heroku ps:scale '.implode(' ', array_map(static fn (string $type): string => "{$type}=0", $workers[$id]))." --app {$name}";
            }
        }

        return [new ImportCutoverHintData(
            $workers === []
                ? 'Before Copy latest data, turn on maintenance mode at Heroku so nothing writes to the old database.'
                : 'Before Copy latest data, turn on maintenance mode at Heroku and scale the workers to 0, so nothing writes to the old database.',
            $commands,
        )];
    }

    /**
     * @return array{summary: string, token: string, where: string, scopes: list<string>, note?: string, command?: string, scope?: array{string, string, string}}
     */
    private static function guide(ImportSourceKind $kind): array
    {
        return match ($kind) {
            ImportSourceKind::Dokploy => [
                'summary' => 'Projects, apps, Compose stacks, databases with their data, variables, domains and scheduled jobs.',
                'token' => 'API key',
                'where' => 'Settings → Profile → API/CLI → Generate API key (an owner or admin account)',
                'scopes' => ['Read projects, applications, Compose stacks and databases', 'Read variables and their values', 'Read domains, mounts and scheduled jobs', 'Read where backups are stored, to copy the newest dump'],
            ],
            ImportSourceKind::Coolify => [
                'summary' => 'Projects, applications, services, databases with their data, variables, domains and scheduled tasks.',
                'token' => 'API token',
                'where' => 'Keys & Tokens → API tokens, with the read and read:sensitive permissions',
                'scopes' => ['Read projects, environments, applications and services', 'Read databases and their connection details', 'Read variables and their values (read:sensitive)', 'Read domains and scheduled tasks'],
            ],
            ImportSourceKind::Railway => [
                'summary' => 'Projects, services, databases with their data, variables with their references, domains and cron schedules.',
                'token' => 'Account or team token',
                'where' => 'Account Settings → Tokens → Create token (an account token, or a team token for one team)',
                'scopes' => ['Read projects, environments and services', 'Read variables, keeping references between services', 'Read domains, volumes and cron schedules', 'Read database connection details for the copy'],
            ],
            ImportSourceKind::Heroku => [
                'summary' => 'Pipelines and apps, Postgres with its data, Key-Value Store, config vars, domains and release commands.',
                'token' => 'Authorization token',
                'where' => 'Account Settings → Applications → Authorizations → Create authorization',
                'scopes' => ['Read apps, pipelines, formation and add-ons', 'Read config vars and their values (read-protected)', 'Read domains and builds'],
                'note' => 'Give it the read-protected scope. With read, Heroku hides config vars.',
                'command' => 'heroku authorizations:create --scope read-protected --description launchroom',
                'scope' => ['Team', 'A Heroku team’s name, to import only its apps. Leave it empty for every app the token reaches.', 'acme'],
            ],
            ImportSourceKind::Vercel => [
                'summary' => 'Projects, environment variables, domains and cron jobs, and Marketplace databases with their data.',
                'token' => 'Access token',
                'where' => 'Account Settings → Tokens → Create Token',
                'scopes' => ['Read projects and their latest production deployment', 'Read environment variables (Sensitive values stay hidden)', 'Read domains and DNS records on Vercel', 'Read the connection strings of Marketplace databases'],
                'note' => 'Set its scope to your account or one team, not a project.',
                'scope' => ['Team', 'The team’s slug from its address, vercel.com/<slug>. Leave it empty for every team the token reaches.', 'acme'],
            ],
            ImportSourceKind::Netlify => [
                'summary' => 'Sites, environment variables by deploy context, domains, redirects, headers and Netlify Database.',
                'token' => 'Personal access token',
                'where' => 'User settings → Applications → Personal access tokens → New access token',
                'scopes' => ['Read sites, deploys and build settings', 'Read environment variables (secret values stay hidden)', 'Read domains and DNS records on Netlify', 'Read the Netlify Database connection (team owners)'],
                'note' => 'For a team with SAML single sign-on, allow access to it when you create the token. Copying Netlify Database needs a team owner’s token.',
                'scope' => ['Team', 'The team’s slug, to import only its sites. Leave it empty for every team the token reaches.', 'acme'],
            ],
            ImportSourceKind::Render => [
                'summary' => 'Services, workers, cron jobs, static sites, environment groups, Postgres with its data and Key Value.',
                'token' => 'API key',
                'where' => 'Account Settings → API Keys → Create API Key',
                'scopes' => ['Read workspaces, projects and services', 'Read environment variables, environment groups and secret files', 'Read custom domains and routes', 'Read Postgres connection details for the copy'],
                'note' => 'A read-only key is enough: pick Read only when Render offers it.',
                'scope' => ['Workspace', 'A workspace ID (tea-…) from Workspace Settings, to import only that workspace. Leave it empty for every workspace the key reaches.', 'tea-…'],
            ],
            ImportSourceKind::Supabase => [
                'summary' => 'Each project as launchroom’s Supabase: its database with sign-in users and storage records, keys, Auth and API settings.',
                'token' => 'Access token',
                'where' => 'Account → Access Tokens → Generate new token (a fine-grained token limited to the organization or projects to import)',
                'scopes' => [
                    'Read: Organizations and Projects, to list what to import',
                    'Read: API key secrets and Data API JWT secret, to keep the project’s keys so apps and signed-in users keep working',
                    'Read: Auth config, Data API config, Storage, Edge Functions, Connection pooling and Network restrictions',
                    'Read and write: Database. launchroom only opens a temporary read-only login for the copy, which Supabase files under write access; nothing in the database changes',
                ],
                'note' => 'Supabase shows each permission as Read only or Read and write. Database needs Read and write for the temporary login; everything else is Read only.',
                'scope' => ['Organization or project', 'An organization slug or a project ref (the 20 letters in the project’s URL), to import only that. Leave it empty for every project the token reaches.', 'abcdefghijklmnopqrst'],
            ],
            ImportSourceKind::Fly => [
                'summary' => 'Apps and their process groups, scheduled Machines, environment values, volumes, certificates, and Fly Postgres or Managed Postgres with their data.',
                'token' => 'Read-only token',
                'where' => 'Run fly tokens create readonly in a terminal, or Dashboard → Tokens (a read-only token for the organization)',
                'scopes' => ['Read apps and their Machines in one organization', 'Read environment values (secrets stay hidden: only their names)', 'Read volumes and certificates', 'Read Managed Postgres clusters'],
                'note' => 'Paste the whole token, including FlyV1 at the start. Fly never hands out secret values, so launchroom asks for them.',
                'command' => 'fly tokens create readonly',
                'scope' => ['Organization', 'The organization’s slug (fly orgs list shows it). Leave it empty for your personal organization.', 'acme'],
            ],
            ImportSourceKind::CapRover => [
                'summary' => 'Apps, one-click databases with their data, variables, volumes, custom domains and instance counts.',
                'token' => 'Dashboard password',
                'where' => 'The password you sign in to the CapRover dashboard with',
                'scopes' => ['Sign in once and keep only CapRover’s session, never the password', 'Read projects and app definitions: variables, volumes, port mappings, domains', 'Read the repository each app deploys from'],
                'note' => 'CapRover has no API keys. launchroom signs in once with the password and keeps only the session CapRover hands back, which ends on its own after 20 days.',
            ],
            ImportSourceKind::Portainer => [
                'summary' => 'Stacks through the Compose import, standalone containers, databases with their data and domains from proxy labels.',
                'token' => 'Access token',
                'where' => 'My account → Access tokens → Add access token (an administrator account)',
                'scopes' => ['Read environments and stacks with their Compose files and variables', 'List and inspect containers and images through Portainer (read only)', 'Read domains from Traefik, Caddy or nginx-proxy labels'],
                'note' => 'Use an administrator’s token: a standard user’s token only sees what is shared with that user.',
            ],
            ImportSourceKind::DockerHost => [
                'summary' => 'Containers on one of your servers that run without a platform (docker compose, docker run): services, databases, variables, volumes and domains from proxy labels.',
                'token' => 'Server',
                'where' => 'One of your servers, with reading allowed on the server itself',
                'scopes' => ['Read container settings and variables', 'Read volume names and sizes, and networks', 'Nothing on the server is changed, and launchroom’s own containers are never read'],
                'note' => 'Allow it on the server first: sudo ./launchroom host-inspection on. It turns itself off after 7 days.',
            ],
        };
    }
}
