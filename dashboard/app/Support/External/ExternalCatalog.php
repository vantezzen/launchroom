<?php

declare(strict_types=1);

namespace App\Support\External;

use App\Enums\DatabaseEngine;
use App\Enums\External\ExternalPresetKind;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Filesystem\Filesystem;
use LogicException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The external service presets (D162): one YAML file per provider in
 * resources/external-services, checked against
 * resources/schema/launchroom.external-service.v1.json and the rules in
 * lint() by the catalog test. Files are part of the release and reviewed
 * like code; a file that doesn't parse is left out (and fails the test).
 * Services store the id: a shipped id is never renamed or removed.
 */
final class ExternalCatalog
{
    public const string SCHEMA_ID = 'https://launchroom.vantezzen.io/schema/launchroom.external-service.v1.json';

    /** @var array<string, ExternalPresetDefinition>|null */
    private static ?array $presets = null;

    public static function directory(): string
    {
        return resource_path('external-services');
    }

    public static function schemaPath(): string
    {
        return resource_path('schema/launchroom.external-service.v1.json');
    }

    /**
     * @return array<string, ExternalPresetDefinition> by id, ordered by category then name (the generic ones last in theirs)
     */
    public static function all(): array
    {
        if (self::$presets !== null) {
            return self::$presets;
        }

        $presets = [];

        foreach (self::paths() as $id => $path) {
            try {
                $presets[$id] = self::parse(self::read($path), $id);
            } catch (ExternalPresetInvalid) {
                continue;
            }
        }

        $order = array_flip(array_keys(ExternalPresetDefinition::CATEGORIES));
        uasort($presets, static fn (ExternalPresetDefinition $a, ExternalPresetDefinition $b): int => [$order[$a->category] ?? 99, ! $a->provider, $a->name] <=> [$order[$b->category] ?? 99, ! $b->provider, $b->name]);

        return self::$presets = $presets;
    }

    public static function find(?string $id): ?ExternalPresetDefinition
    {
        return $id === null ? null : self::all()[$id] ?? null;
    }

    /**
     * @throws LogicException for an id the catalog doesn't have
     */
    public static function get(string $id): ExternalPresetDefinition
    {
        return self::find($id) ?? throw new LogicException("No external service preset {$id}.");
    }

    /**
     * The generic preset of a database engine (imports, detection).
     */
    public static function forEngine(DatabaseEngine $engine): ?ExternalPresetDefinition
    {
        return match ($engine) {
            DatabaseEngine::Postgres => self::find('postgres'),
            DatabaseEngine::MySql, DatabaseEngine::MariaDb => self::find('mysql'),
            DatabaseEngine::MongoDb => self::find('mongodb'),
            DatabaseEngine::Redis, DatabaseEngine::Valkey => self::find('redis'),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::all());
    }

    /**
     * @return array<string, string> id => path
     */
    public static function paths(): array
    {
        $paths = [];

        foreach (glob(self::directory().'/*.yaml') ?: [] as $path) {
            $paths[basename($path, '.yaml')] = $path;
        }

        ksort($paths);

        return $paths;
    }

    /**
     * Problems per file: the schema, then launchroom's rules (names a
     * signal points at exist, patterns compile, a check's URL has no
     * variables, no two presets claim the same name).
     *
     * @return array<string, list<string>>
     */
    public static function lint(): array
    {
        $validator = new Validator;
        $validator->resolver()?->registerFile(self::SCHEMA_ID, self::schemaPath());
        $problems = [];
        $claimed = [];

        foreach (self::paths() as $id => $path) {
            $problems[$id] = [];

            try {
                $raw = Yaml::parse(self::read($path));
            } catch (ParseException $e) {
                $problems[$id][] = 'YAML: '.$e->getMessage();

                continue;
            }

            $result = $validator->validate(json_decode((string) json_encode($raw)), self::SCHEMA_ID);
            $error = $result->error();

            if ($error instanceof ValidationError) {
                foreach ((new ErrorFormatter)->format($error, false) as $pointer => $message) {
                    $problems[$id][] = "schema {$pointer}: ".(is_string($message) ? $message : (string) json_encode($message));
                }

                continue;
            }

            try {
                $preset = self::parse(self::read($path), $id);
            } catch (ExternalPresetInvalid $e) {
                $problems[$id][] = $e->getMessage();

                continue;
            }

            $problems[$id] = [...$problems[$id], ...self::rules($preset)];

            foreach ($preset->detect->keys as $key) {
                if (isset($claimed[$key])) {
                    $problems[$id][] = "detect.keys: {$key} is claimed by {$claimed[$key]} too.";
                }

                $claimed[$key] = $id;
            }
        }

        return $problems;
    }

    /**
     * @throws ExternalPresetInvalid
     */
    public static function parse(string $yaml, string $id): ExternalPresetDefinition
    {
        try {
            $data = Yaml::parse($yaml);
        } catch (ParseException $e) {
            throw new ExternalPresetInvalid('YAML: '.$e->getMessage(), $e->getCode(), $e);
        }

        if (! is_array($data) || ($data['schema'] ?? null) !== 'launchroom.external-service/v1') {
            throw new ExternalPresetInvalid('Not a launchroom.external-service/v1 file.');
        }

        if (($data['id'] ?? null) !== $id) {
            throw new ExternalPresetInvalid("id must be the file name ({$id}).");
        }

        $kind = ExternalPresetKind::tryFrom(self::str($data, 'kind')) ?? throw new ExternalPresetInvalid('Unknown kind.');
        $engine = isset($data['engine']) ? DatabaseEngine::tryFrom(self::str($data, 'engine')) : null;

        if ($kind === ExternalPresetKind::Database && ! $engine instanceof DatabaseEngine) {
            throw new ExternalPresetInvalid('A database preset names its engine.');
        }

        $variables = [];

        foreach (self::list($data, 'variables') as $variable) {
            $choices = [];

            foreach (self::list($variable, 'choices') as $choice) {
                $choices[self::str($choice, 'value')] = self::str($choice, 'label');
            }

            $variables[] = new ExternalVariableSpec(
                key: self::str($variable, 'key'),
                label: self::str($variable, 'label'),
                secret: (bool) ($variable['secret'] ?? true),
                required: (bool) ($variable['required'] ?? true),
                placeholder: self::optional($variable, 'placeholder'),
                hint: self::optional($variable, 'hint'),
                pattern: self::optional($variable, 'pattern'),
                patternMessage: self::optional($variable, 'pattern_message'),
                choices: $choices,
                aliases: self::strings($variable, 'aliases'),
                laravel: isset($variable['laravel']) ? self::strings($variable, 'laravel') : null,
            );
        }

        $smtp = null;

        if (isset($data['smtp']) && is_array($data['smtp'])) {
            $smtp = isset($data['smtp']['builtin'])
                ? new ExternalSmtpTemplate(builtin: self::str($data['smtp'], 'builtin'))
                : new ExternalSmtpTemplate(
                    host: self::str($data['smtp'], 'host'),
                    port: is_int($data['smtp']['port'] ?? null) ? (string) $data['smtp']['port'] : self::str($data['smtp'], 'port'),
                    username: self::optional($data['smtp'], 'username') ?? '',
                    password: self::optional($data['smtp'], 'password') ?? '',
                );
        }

        if ($kind === ExternalPresetKind::Email && ! $smtp instanceof ExternalSmtpTemplate) {
            throw new ExternalPresetInvalid('An email preset says how its SMTP rows follow (smtp).');
        }

        $check = null;

        if (isset($data['check']) && is_array($data['check'])) {
            $outcomes = [];

            foreach (self::list($data['check'], 'outcomes') as $outcome) {
                $statuses = [];

                foreach (is_array($outcome['status'] ?? null) ? $outcome['status'] : [] as $status) {
                    $statuses[] = is_int($status) ? $status : (is_scalar($status) ? (string) $status : '');
                }

                $json = [];

                foreach (is_array($outcome['json'] ?? null) ? $outcome['json'] : [] as $field => $value) {
                    $json[(string) $field] = is_scalar($value) ? (string) $value : '';
                }

                $outcomes[] = new ExternalCheckOutcome($statuses, $json, self::str($outcome, 'result') === 'passed', self::str($outcome, 'message'));
            }

            $headers = [];

            foreach (is_array($data['check']['headers'] ?? null) ? $data['check']['headers'] : [] as $name => $value) {
                $headers[(string) $name] = is_scalar($value) ? (string) $value : '';
            }

            $check = new ExternalCheckSpec(
                builtin: self::optional($data['check'], 'builtin'),
                url: self::optional($data['check'], 'url'),
                headers: $headers,
                outcomes: $outcomes,
            );
        }

        $detect = is_array($data['detect'] ?? null) ? $data['detect'] : [];

        return new ExternalPresetDefinition(
            id: $id,
            name: self::str($data, 'name'),
            category: self::str($data, 'category'),
            logo: self::str($data, 'logo'),
            serviceName: self::str($data, 'service_name'),
            kind: $kind,
            provider: (bool) ($data['provider'] ?? true),
            engine: $engine,
            variables: $variables,
            smtp: $smtp,
            check: $check,
            detect: new ExternalDetectSpec(
                keys: self::strings($detect, 'keys'),
                values: array_map(static fn (array $value): array => ['variable' => self::str($value, 'variable'), 'pattern' => self::str($value, 'pattern')], self::list($detect, 'values')),
                hosts: array_map(static fn (array $host): array => ['variable' => self::str($host, 'variable'), 'suffix' => ltrim(strtolower(self::str($host, 'suffix')), '.')], self::list($detect, 'hosts')),
            ),
            docs: self::optional($data, 'docs'),
            keywords: self::strings($data, 'keywords'),
            urlPlaceholder: is_array($data['url'] ?? null) ? self::optional($data['url'], 'placeholder') : null,
            urlHint: is_array($data['url'] ?? null) ? self::optional($data['url'], 'hint') : null,
        );
    }

    /**
     * launchroom's rules beyond the schema.
     *
     * @return list<string>
     */
    private static function rules(ExternalPresetDefinition $preset): array
    {
        $problems = [];
        $keys = array_map(static fn (ExternalVariableSpec $variable): string => $variable->key, $preset->variables);
        $names = array_merge(...array_map(static fn (ExternalVariableSpec $variable): array => $variable->names(), [...$preset->variables, new ExternalVariableSpec('', '')]));
        $targets = $preset->kind === ExternalPresetKind::Database ? [$preset->urlKey()] : $keys;

        if (count(array_unique($keys)) !== count($keys)) {
            $problems[] = 'variables: each key once.';
        }

        if ($preset->sendsEmail() && in_array(ExternalPresetVariables::FROM, $keys, true)) {
            $problems[] = 'variables: an email preset gets its from address on its own.';
        }

        if ($preset->provider && $preset->kind !== ExternalPresetKind::Values && $preset->docs === null) {
            $problems[] = 'docs: a provider names the documentation its variable names come from.';
        }

        if (! array_key_exists($preset->category, ExternalPresetDefinition::CATEGORIES)) {
            $problems[] = "category: unknown {$preset->category}.";
        }

        foreach ($preset->variables as $variable) {
            if ($variable->pattern !== null && @preg_match('~'.$variable->pattern.'~', '') === false) {
                $problems[] = "variables.{$variable->key}.pattern doesn’t compile.";
            }
        }

        foreach ($preset->detect->keys as $key) {
            if (! in_array($key, $names, true)) {
                $problems[] = "detect.keys: {$key} isn’t a name of one of the variables.";
            }
        }

        foreach ($preset->detect->values as $value) {
            if (! in_array($value['variable'], $targets, true)) {
                $problems[] = "detect.values: {$value['variable']} isn’t one of the variables.";
            }

            if (@preg_match('~'.$value['pattern'].'~', '') === false) {
                $problems[] = "detect.values: {$value['pattern']} doesn’t compile.";
            }
        }

        foreach ($preset->detect->hosts as $host) {
            if (! in_array($host['variable'], $targets, true)) {
                $problems[] = "detect.hosts: {$host['variable']} isn’t one of the variables.";
            }
        }

        $smtp = $preset->smtp;

        if ($smtp instanceof ExternalSmtpTemplate && ! $smtp->isSes()) {
            foreach ([$smtp->host, $smtp->port, $smtp->username, $smtp->password] as $part) {
                $variable = ExternalSmtpTemplate::variableOf($part);

                if ($variable !== null && ! in_array($variable, $keys, true)) {
                    $problems[] = "smtp: {$part} isn’t one of the variables.";
                } elseif ($variable === null && str_contains($part, '{')) {
                    $problems[] = "smtp: {$part} is a literal or exactly one {VARIABLE}.";
                }
            }
        }

        $check = $preset->check;

        if ($check instanceof ExternalCheckSpec && $check->builtin === null) {
            if ($check->url === null || str_contains($check->url, '{') || ! str_starts_with($check->url, 'https://')) {
                $problems[] = 'check.url: a fixed https URL, no variables in it.';
            }

            foreach ($check->headers as $name => $value) {
                preg_match_all('/\{([A-Z][A-Z0-9_]*)\}/', $value, $matches);

                foreach ($matches[1] as $variable) {
                    if (! in_array($variable, $keys, true)) {
                        $problems[] = "check.headers.{$name}: {$variable} isn’t one of the variables.";
                    }
                }
            }
        }

        if ($check instanceof ExternalCheckSpec && $check->builtin === 'ses' && ! ($smtp?->isSes() ?? false)) {
            $problems[] = 'check: builtin ses needs smtp builtin ses.';
        }

        if ($check instanceof ExternalCheckSpec && $check->builtin === 'smtp' && ! $preset->sendsEmail()) {
            $problems[] = 'check: builtin smtp is for email presets.';
        }

        return $problems;
    }

    private static function read(string $path): string
    {
        try {
            return (new Filesystem)->get($path);
        } catch (FileNotFoundException) {
            throw new ExternalPresetInvalid("Can’t read {$path}.");
        }
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : throw new ExternalPresetInvalid("{$key} is missing.");
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function optional(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private static function strings(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? array_values(array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)) : [];
    }

    /**
     * @param  array<mixed>  $data
     * @return list<array<mixed>>
     */
    private static function list(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }
}
