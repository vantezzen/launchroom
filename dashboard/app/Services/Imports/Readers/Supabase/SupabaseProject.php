<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Supabase;

use App\Data\Imports\DataAccess;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceBucket;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceTemplate;
use App\Data\Imports\SourceTemplateVariable;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\SourceBucketKind;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use App\Support\Protocol\Grammar;

/**
 * One Supabase project as the Supabase template (docs/25 §2.4): its keys
 * (the legacy JWT secret and the anon and service_role keys, kept when
 * Supabase hands them out, so clients and signed-in users keep working),
 * Auth's settings (providers and SMTP with their secrets as questions), the
 * Data API's settings, the database's temporary login on the session
 * pooler with its network restrictions, and what stays at Supabase
 * (Storage files, Edge Functions, hooks) as notes.
 */
final readonly class SupabaseProject
{
    /** A project ref: 20 lowercase letters. */
    public const string REF = '/^[a-z]{20}$/D';

    /** The template's services (keys in resources/templates/supabase.yaml). */
    public const string GATEWAY = 'kong';

    public const string AUTH = 'auth';

    public const string REST = 'rest';

    public const string DATABASE = 'db';

    /**
     * Auth providers launchroom's Auth (GoTrue) reads as GOTRUE_EXTERNAL_<NAME>_*,
     * with whether they need the provider's own URL.
     */
    private const array PROVIDERS = [
        'apple' => false, 'azure' => true, 'bitbucket' => false, 'discord' => false, 'facebook' => false,
        'figma' => false, 'github' => false, 'gitlab' => true, 'google' => false, 'kakao' => false,
        'keycloak' => true, 'linkedin_oidc' => false, 'notion' => false, 'slack_oidc' => false,
        'spotify' => false, 'twitch' => false, 'twitter' => false, 'workos' => true, 'zoom' => false,
    ];

    private const array HOOKS = ['custom_access_token', 'mfa_verification_attempt', 'password_verification_attempt', 'send_sms', 'send_email', 'before_user_created', 'after_user_created'];

    /** Sizes and counts for the plan, read through the read-only SQL endpoint (beta). */
    private const string SIZES = 'select pg_database_size(current_database()) as size_bytes, '
        .'(select count(*) from auth.users) as auth_users, '
        .'(select count(*) from storage.objects) as storage_objects, '
        ."(select coalesce(sum((metadata->>'size')::bigint), 0) from storage.objects) as storage_bytes";

    public function __construct(
        private SupabaseApi $api,
        private SourceConnection $connection,
        private SealedValues $values,
    ) {}

    /**
     * @param  array<array-key, mixed>  $project  a row of GET /v1/projects
     * @return array{project: SourceProject|null, warnings: list<string>}
     *
     * @throws SourceReaderFailed
     */
    public function read(array $project): array
    {
        $ref = (string) V::string($project, 'ref');
        $name = V::string($project, 'name') ?? $ref;
        $status = V::string($project, 'status');
        $path = '/v1/projects/'.$ref;

        if ($status !== 'ACTIVE_HEALTHY') {
            return ['project' => null, 'warnings' => ["{$name} isn’t running at Supabase (".strtolower(str_replace('_', ' ', (string) $status)).'). Restore it there first to import it.']];
        }

        $variables = [];
        $notes = [];
        $unsupported = [];

        $postgrest = $this->optional($path.'/postgrest') ?? [];
        $sizes = $this->sizes($path);

        $this->keys($name, $path, $postgrest, $variables, $notes);
        $this->auth($path, $variables, $notes, $unsupported);
        $this->rest($postgrest, $variables);
        $buckets = $this->storage($ref, V::string($project, 'region'), $path, $sizes);
        $this->functions($path, $unsupported);

        $version = V::string(V::object($project, 'database'), 'version');
        $notes[] = "Apps reach it at its launchroom address instead of https://{$ref}.supabase.co: update SUPABASE_URL (NEXT_PUBLIC_SUPABASE_URL) wherever it is set.";

        $service = new SourceService(
            ref: $ref,
            name: $name,
            kind: SourceServiceKind::Template,
            domains: $this->domains($path),
            hostnames: ["{$ref}.supabase.co"],
            unsupported: $unsupported,
            template: new SourceTemplate(
                id: 'supabase',
                variables: $variables,
                database: self::DATABASE,
                data: $this->access($ref, $path),
                profile: 'supabase',
                dataBytes: V::int($sizes, 'size_bytes'),
                dataVersion: $version === null ? null : (preg_match('/^(\d+(?:\.\d+)?)/', $version, $m) === 1 ? $m[1] : null),
                notes: $notes,
            ),
        );

        return ['project' => new SourceProject($ref, $name, [new SourceEnvironment($ref.'@production', 'production', isProduction: true, services: [$service], buckets: $buckets)]), 'warnings' => []];
    }

    /**
     * A temporary read-only login on the session pooler (IPv4, port 5432):
     * `postgresql://<role>.<ref>:<password>@<pooler host>:5432/<db>?sslmode=require`.
     * Null when Supabase names no pooler.
     *
     * @throws SourceReaderFailed
     */
    public function login(string $ref): ?string
    {
        $path = '/v1/projects/'.$ref;
        $pooler = array_find($this->rows($this->api->get($this->connection, $path.'/config/database/pooler')), static fn (array $row): bool => (V::string($row, 'database_type') ?? 'PRIMARY') === 'PRIMARY');
        $host = $pooler === null ? null : V::string($pooler, 'db_host');

        if ($host === null || preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host) !== 1) {
            return null;
        }

        try {
            $role = $this->api->post($this->connection, $path.'/cli/login-role', ['read_only' => true]) ?? [];
        } catch (SourceReaderFailed $e) {
            throw $e->reason === SourceFailureReason::MissingScope
                ? SourceReaderFailed::missingScopes('This token can’t open a database login at Supabase, so the data can’t be copied.', [new MissingScope('database', 'Give the token Read and write access to Database: launchroom opens a temporary read-only login for the copy, which Supabase files under write access.')])
                : $e;
        }

        $user = V::string($role, 'role');
        $password = $role['password'] ?? null;

        if ($user === null || ! is_string($password) || $password === '') {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'Supabase answered the database login in a shape launchroom doesn’t know.');
        }

        return V::url('postgresql', $user.'.'.$ref, $password, $host, 5432, V::string($pooler, 'db_name') ?? 'postgres', 'sslmode=require');
    }

    /**
     * The legacy JWT secret and the anon and service_role keys: kept when
     * Supabase hands them out (the Data API JWT secret, the revealed legacy
     * keys), so every client and every signed-in session keeps working.
     *
     * @param  array<array-key, mixed>  $postgrest  GET /postgrest (the Data API's settings and JWT secret)
     * @param  list<SourceTemplateVariable>  $variables
     * @param  list<string>  $notes
     */
    private function keys(string $name, string $path, array $postgrest, array &$variables, array &$notes): void
    {
        $secret = V::string($postgrest, 'jwt_secret');
        $keys = $this->rows($this->optional($path.'/api-keys', ['reveal' => 'true']));
        $legacy = $this->optional($path.'/api-keys/legacy');
        $legacyOn = $legacy === null || ($legacy['enabled'] ?? true) !== false;
        $key = static fn (string $role): ?string => V::string(array_find($keys, static fn (array $row): bool => V::string($row, 'type') === 'legacy' && V::string($row, 'name') === $role) ?? [], 'api_key');
        $anon = $legacyOn ? $key('anon') : null;
        $service = $legacyOn ? $key('service_role') : null;
        $signing = V::rows($this->optional($path.'/config/auth/signing-keys') ?? [], 'keys');
        $asymmetric = array_any($signing, static fn (array $row): bool => V::string($row, 'status') === 'in_use' && V::string($row, 'algorithm') !== 'HS256');

        if ($secret !== null && $anon !== null && $service !== null) {
            $variables[] = $this->value(self::GATEWAY, 'JWT_SECRET', $secret, true);
            $variables[] = $this->value(self::GATEWAY, 'ANON_KEY', $anon, false);
            $variables[] = $this->value(self::GATEWAY, 'SERVICE_ROLE_KEY', $service, true);
            $notes[] = $asymmetric
                ? 'Keeps the project’s JWT secret and its anon and service_role keys, so apps keep their keys. Supabase signs sign-ins with a newer signing key there, so signed-in users sign in again here.'
                : 'Keeps the project’s JWT secret and its anon and service_role keys, so apps keep their keys and signed-in users stay signed in.';
        } else {
            $notes[] = 'Gets a new JWT secret and new anon and service_role keys: '.($secret === null ? 'the token can’t read the project’s JWT secret' : 'the project’s legacy API keys are turned off').'. Update the anon key (NEXT_PUBLIC_SUPABASE_ANON_KEY) and the service role key (SUPABASE_SERVICE_ROLE_KEY) in every app that uses '.$name.', and signed-in users sign in again.';
        }

        if (array_any($keys, static fn (array $row): bool => in_array(V::string($row, 'type'), ['publishable', 'secret'], true))) {
            $notes[] = 'The publishable and secret keys (sb_publishable_…, sb_secret_…) don’t work here: launchroom’s Supabase checks the anon and service_role keys. Apps that use the new keys switch to those.';
        }
    }

    /**
     * Auth (GoTrue) settings onto the template's auth service: the site URL,
     * redirect URLs, sign-up and email settings, SMTP and enabled providers
     * (their secrets are never handed out: questions); what launchroom's
     * Auth doesn't take is a note.
     *
     * @param  list<SourceTemplateVariable>  $variables
     * @param  list<string>  $notes
     * @param  list<SourceUnsupported>  $unsupported
     */
    private function auth(string $path, array &$variables, array &$notes, array &$unsupported): void
    {
        $auth = $this->optional($path.'/config/auth');

        if ($auth === null) {
            $notes[] = 'The token can’t read Auth’s settings, so Auth starts with the template’s: sign-ups on, confirmed right away.';

            return;
        }

        $plain = function (string $key, ?string $value) use (&$variables): void {
            if ($value !== null) {
                $variables[] = $this->value(self::AUTH, $key, $value, false);
            }
        };
        $flag = static fn (string $key): ?string => array_key_exists($key, $auth) && is_bool($auth[$key]) ? ($auth[$key] ? 'true' : 'false') : null;

        $plain('GOTRUE_SITE_URL', V::string($auth, 'site_url'));
        $plain('GOTRUE_URI_ALLOW_LIST', V::string($auth, 'uri_allow_list'));
        $plain('GOTRUE_DISABLE_SIGNUP', $flag('disable_signup'));
        $plain('GOTRUE_EXTERNAL_EMAIL_ENABLED', $flag('external_email_enabled'));
        $plain('GOTRUE_EXTERNAL_ANONYMOUS_USERS_ENABLED', $flag('external_anonymous_users_enabled'));
        $plain('GOTRUE_SECURITY_REFRESH_TOKEN_ROTATION_ENABLED', $flag('refresh_token_rotation_enabled'));
        $plain('GOTRUE_JWT_EXP', V::int($auth, 'jwt_exp') === null ? null : (string) V::int($auth, 'jwt_exp'));
        $plain('GOTRUE_PASSWORD_MIN_LENGTH', V::int($auth, 'password_min_length') === null ? null : (string) V::int($auth, 'password_min_length'));

        $smtp = V::string($auth, 'smtp_host');

        if ($smtp !== null) {
            $plain('GOTRUE_SMTP_HOST', $smtp);
            $plain('GOTRUE_SMTP_PORT', V::string($auth, 'smtp_port'));
            $plain('GOTRUE_SMTP_USER', V::string($auth, 'smtp_user'));
            $plain('GOTRUE_SMTP_ADMIN_EMAIL', V::string($auth, 'smtp_admin_email'));
            $plain('GOTRUE_SMTP_SENDER_NAME', V::string($auth, 'smtp_sender_name'));
            $plain('GOTRUE_MAILER_AUTOCONFIRM', $flag('mailer_autoconfirm'));
            $variables[] = $this->unreadable(self::AUTH, 'GOTRUE_SMTP_PASS');
        } else {
            $notes[] = 'Auth sent its emails through Supabase’s own mail service. Here sign-ups are confirmed right away until you add an SMTP server (GOTRUE_SMTP_* on Auth).';
        }

        $providers = [];

        foreach (self::PROVIDERS as $provider => $hasUrl) {
            if (($auth['external_'.$provider.'_enabled'] ?? false) !== true) {
                continue;
            }

            $env = 'GOTRUE_EXTERNAL_'.strtoupper($provider);
            $providers[] = ucfirst(str_replace(['_oidc', '_'], ['', ' '], $provider));
            $plain($env.'_ENABLED', 'true');
            $plain($env.'_CLIENT_ID', V::string($auth, 'external_'.$provider.'_client_id'));

            if ($hasUrl) {
                $plain($env.'_URL', V::string($auth, 'external_'.$provider.'_url'));
            }

            $variables[] = $this->unreadable(self::AUTH, $env.'_SECRET');
            $variables[] = new SourceTemplateVariable(self::AUTH, new SourceVariable($env.'_REDIRECT_URI'), '${{'.self::GATEWAY.'.PUBLIC_URL}}/auth/v1/callback');
        }

        if ($providers !== []) {
            $notes[] = 'Sign-in with '.implode(', ', $providers).' moves along. In each provider’s console, add the launchroom address followed by /auth/v1/callback as a redirect URL.';
        }

        foreach (self::HOOKS as $hook) {
            if (($auth['hook_'.$hook.'_enabled'] ?? false) === true) {
                $unsupported[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'The Auth hook '.str_replace('_', ' ', $hook).' isn’t carried over: add it to Auth’s variables (GOTRUE_HOOK_*) after the import.');
            }
        }

        $extras = array_filter([
            'phone sign-in' => ($auth['external_phone_enabled'] ?? false) === true,
            'SAML single sign-on' => ($auth['saml_enabled'] ?? false) === true,
            'CAPTCHA' => ($auth['security_captcha_enabled'] ?? false) === true,
        ]);

        if ($extras !== []) {
            $unsupported[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, ucfirst(implode(', ', array_keys($extras))).' isn’t carried over: their providers’ secrets stay at Supabase. Set them up on Auth after the import.');
        }
    }

    /**
     * The Data API's exposed schemas and limits onto the template's REST API.
     *
     * @param  array<array-key, mixed>  $postgrest
     * @param  list<SourceTemplateVariable>  $variables
     */
    private function rest(array $postgrest, array &$variables): void
    {
        foreach (['PGRST_DB_SCHEMAS' => V::string($postgrest, 'db_schema'), 'PGRST_DB_EXTRA_SEARCH_PATH' => V::string($postgrest, 'db_extra_search_path'), 'PGRST_DB_MAX_ROWS' => V::string($postgrest, 'max_rows')] as $key => $value) {
            if ($value !== null && preg_match('/^[A-Za-z0-9_, ]{1,512}$/D', $value) === 1) {
                $variables[] = $this->value(self::REST, $key, $value, false);
            }
        }
    }

    /**
     * Storage (D144): the buckets and file records come with the database;
     * the files are copied into the template's storage through Supabase's
     * S3 protocol endpoint with S3 keys the user creates in Supabase's
     * dashboard (no API hands them out). Sizes are the project's totals,
     * listed on its first bucket.
     *
     * @param  array<array-key, mixed>  $sizes
     * @return list<SourceBucket>
     */
    private function storage(string $ref, ?string $region, string $path, array $sizes): array
    {
        $buckets = [];
        $first = true;

        foreach ($this->rows($this->optional($path.'/storage/buckets')) as $row) {
            $name = V::string($row, 'name');

            if ($name === null || preg_match(Grammar::OBJECT_BUCKET, $name) !== 1) {
                continue;
            }

            $public = V::bool($row, 'public');
            $buckets[] = new SourceBucket(
                ref: 'supabase:'.$ref.':'.$name,
                name: $name,
                kind: SourceBucketKind::Supabase,
                endpoint: "https://{$ref}.storage.supabase.co",
                path: '/storage/v1/s3',
                region: $region !== null && preg_match(Grammar::REGION, $region) === 1 ? $region : null,
                bucket: $name,
                pathStyle: true,
                public: $public,
                publicUrl: "https://{$ref}.supabase.co/storage/v1/object/public/{$name}/",
                objects: $first ? V::int($sizes, 'storage_objects') : null,
                sizeBytes: $first ? V::int($sizes, 'storage_bytes') : null,
                usedBy: [$ref],
            );
            $first = false;
        }

        return $buckets;
    }

    /**
     * Edge Functions stay at Supabase: launchroom's Supabase doesn't run them.
     *
     * @param  list<SourceUnsupported>  $unsupported
     */
    private function functions(string $path, array &$unsupported): void
    {
        $functions = array_values(array_filter($this->rows($this->optional($path.'/functions')), static fn (array $function): bool => V::string($function, 'status') !== 'REMOVED'));

        if ($functions === []) {
            return;
        }

        $slugs = array_values(array_filter(array_map(static fn (array $function): ?string => V::string($function, 'slug'), $functions), is_string(...)));
        $secrets = array_values(array_filter(array_map(static fn (array $secret): ?string => V::string($secret, 'name'), $this->rows($this->optional($path.'/secrets'))), static fn (?string $name): bool => $name !== null && ! str_starts_with($name, 'SUPABASE_')));

        $unsupported[] = new SourceUnsupported(UnsupportedFeature::PlatformFeature, 'The Edge Functions '.implode(', ', array_slice($slugs, 0, 10)).(count($slugs) > 10 ? ' and '.(count($slugs) - 10).' more' : '').' stay at Supabase: launchroom’s Supabase doesn’t run Edge Functions yet.'.($secrets !== [] ? ' Their secrets ('.implode(', ', array_slice($secrets, 0, 10)).') aren’t readable.' : ''));
    }

    /**
     * The custom hostname in front of the project's API, for the gateway.
     *
     * @return list<SourceDomain>
     */
    private function domains(string $path): array
    {
        $hostname = $this->optional($path.'/custom-hostname') ?? [];
        $name = V::string($hostname, 'custom_hostname');

        return $name !== null && V::string($hostname, 'status') === '5_services_reconfigured' ? [new SourceDomain(strtolower($name), composeService: self::GATEWAY)] : [];
    }

    /**
     * The database through a fresh temporary login, and whether the
     * project's network restrictions let launchroom's servers in.
     */
    private function access(string $ref, string $path): DataAccess
    {
        $url = $this->login($ref);
        $restrictions = $this->optional($path.'/network-restrictions') ?? [];
        $config = V::object($restrictions, 'config');
        $listed = $config['dbAllowedCidrs'] ?? [];
        $cidrs = is_array($listed) ? array_values(array_filter($listed, is_string(...))) : [];
        $restricted = V::string($restrictions, 'entitlement') === 'allowed' && array_key_exists('dbAllowedCidrs', $config) && ! in_array('0.0.0.0/0', $cidrs, true);

        return new DataAccess(
            url: $url === null ? null : $this->values->seal($url),
            public: $url !== null && ! $restricted,
            unlock: DataUnlock::SupabaseNetworkRestrictions,
            allowList: $restricted ? $cidrs : null,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function sizes(string $path): array
    {
        try {
            $rows = $this->api->post($this->connection, $path.'/database/query/read-only', ['query' => self::SIZES]);
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::RateLimited || $e->reason === SourceFailureReason::Unauthorized) {
                throw $e;
            }

            return [];
        }

        return $this->rows($rows)[0] ?? [];
    }

    /**
     * A GET whose answer the import can do without (403 and 404 are null).
     *
     * @param  array<string, string>  $query
     * @return array<array-key, mixed>|null
     *
     * @throws SourceReaderFailed
     */
    private function optional(string $path, array $query = []): ?array
    {
        try {
            return $this->api->get($this->connection, $path, $query);
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::MissingScope) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param  array<array-key, mixed>|null  $answer
     * @return list<array<array-key, mixed>>
     */
    private function rows(?array $answer): array
    {
        return $answer !== null && array_is_list($answer) ? array_values(array_filter($answer, is_array(...))) : [];
    }

    private function value(string $service, string $key, #[\SensitiveParameter] string $value, bool $secret): SourceTemplateVariable
    {
        return new SourceTemplateVariable($service, new SourceVariable($key, $this->values->seal($value), secret: $secret));
    }

    private function unreadable(string $service, string $key): SourceTemplateVariable
    {
        return new SourceTemplateVariable($service, new SourceVariable($key, readable: false, secret: true));
    }
}
