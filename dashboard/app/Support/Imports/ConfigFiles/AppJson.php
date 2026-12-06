<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use App\Support\Variables\VariableKey;
use JsonException;

/**
 * A Heroku `app.json` (https://devcenter.heroku.com/articles/app-json-schema):
 * the variables an app needs with their descriptions and defaults, the
 * review app settings (`environments.review`), scripts, formation, add-ons
 * and buildpacks. Pure; ≤ 64 KiB, nesting ≤ 32, ≤ 500 variables.
 * Variable names that aren't valid keys are counted in `ignored`.
 *
 * Values here are the repository's defaults; readers seal them before
 * they go anywhere.
 */
final readonly class AppJson
{
    public const string FILE = 'app.json';

    public const int MAX_BYTES = 65536;

    public const int MAX_VARIABLES = 500;

    /**
     * @param  array<string, AppJsonVariable>  $env
     * @param  array<string, AppJsonVariable>  $reviewEnv  `environments.review.env`: what review apps set instead
     * @param  array<string, string>  $scripts  `postdeploy`, `pr-predestroy`, ...
     * @param  array<string, string>  $reviewScripts
     * @param  array<string, int>  $formation  process type => quantity
     * @param  list<string>  $addons  plans (`heroku-postgresql:essential-0`)
     * @param  list<string>  $reviewAddons
     * @param  list<string>  $buildpacks  urls or registry names
     * @param  list<string>  $ignored  variable names that aren't valid keys
     */
    public function __construct(
        public ?string $name = null,
        public ?string $stack = null,
        public array $env = [],
        public array $reviewEnv = [],
        public array $scripts = [],
        public array $reviewScripts = [],
        public array $formation = [],
        public array $addons = [],
        public array $reviewAddons = [],
        public array $buildpacks = [],
        public array $ignored = [],
    ) {}

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $text): self
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ConfigFileInvalid::syntax(self::FILE);
        }

        if (! is_array($data) || (array_is_list($data) && $data !== [])) {
            throw ConfigFileInvalid::syntax(self::FILE);
        }

        $ignored = [];
        $review = RepositoryYaml::map(RepositoryYaml::map($data, 'environments'), 'review');

        return new self(
            name: RepositoryYaml::string($data, 'name'),
            stack: RepositoryYaml::string($data, 'stack'),
            env: self::env(RepositoryYaml::map($data, 'env'), $ignored),
            reviewEnv: self::env(RepositoryYaml::map($review, 'env'), $ignored),
            scripts: self::scripts(RepositoryYaml::map($data, 'scripts')),
            reviewScripts: self::scripts(RepositoryYaml::map($review, 'scripts')),
            formation: self::formation(RepositoryYaml::map($data, 'formation')),
            addons: self::addons($data['addons'] ?? null),
            reviewAddons: self::addons($review['addons'] ?? null),
            buildpacks: self::buildpacks($data['buildpacks'] ?? null),
            ignored: array_values(array_unique($ignored)),
        );
    }

    /**
     * The variables a review app gets: the app's own with review's on top.
     *
     * @return array<string, AppJsonVariable>
     */
    public function reviewVariables(): array
    {
        return [...$this->env, ...$this->reviewEnv];
    }

    /**
     * @param  array<array-key, mixed>  $env
     * @param  list<string>  $ignored
     * @return array<string, AppJsonVariable>
     */
    private static function env(array $env, array &$ignored): array
    {
        $variables = [];

        foreach ($env as $key => $entry) {
            $key = (string) $key;

            if (! VariableKey::isValid($key) || count($variables) >= self::MAX_VARIABLES) {
                $ignored[] = $key;

                continue;
            }

            // "KEY": "value" is shorthand for {"value": "value"}.
            $entry = is_array($entry) ? $entry : ['value' => $entry];
            $variables[$key] = new AppJsonVariable(
                key: $key,
                description: RepositoryYaml::string($entry, 'description'),
                value: is_scalar($entry['value'] ?? null) ? (is_bool($entry['value']) ? ($entry['value'] ? 'true' : 'false') : (string) $entry['value']) : null,
                required: ($entry['required'] ?? true) !== false,
                generator: RepositoryYaml::string($entry, 'generator'),
            );
        }

        return $variables;
    }

    /**
     * @param  array<array-key, mixed>  $scripts
     * @return array<string, string>
     */
    private static function scripts(array $scripts): array
    {
        $found = [];

        foreach ($scripts as $name => $command) {
            $command = is_array($command) ? RepositoryYaml::string($command, 'command') : (is_string($command) ? trim($command) : null);

            if ($command !== null && $command !== '' && mb_strlen($command) <= Procfile::MAX_COMMAND) {
                $found[(string) $name] = $command;
            }
        }

        return $found;
    }

    /**
     * @param  array<array-key, mixed>  $formation
     * @return array<string, int>
     */
    private static function formation(array $formation): array
    {
        $found = [];

        foreach ($formation as $type => $entry) {
            if (is_array($entry) && preg_match('/^[A-Za-z0-9_-]{1,63}$/', (string) $type) === 1) {
                $found[(string) $type] = is_int($entry['quantity'] ?? null) ? max(0, $entry['quantity']) : 1;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function addons(mixed $addons): array
    {
        if (! is_array($addons) || ! array_is_list($addons)) {
            return [];
        }

        $plans = [];

        foreach ($addons as $addon) {
            $plan = is_array($addon) ? RepositoryYaml::string($addon, 'plan') : (is_string($addon) ? trim($addon) : null);

            if ($plan !== null && $plan !== '') {
                $plans[] = $plan;
            }
        }

        return $plans;
    }

    /**
     * @return list<string>
     */
    private static function buildpacks(mixed $buildpacks): array
    {
        if (! is_array($buildpacks) || ! array_is_list($buildpacks)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (mixed $pack): ?string => is_array($pack) ? RepositoryYaml::string($pack, 'url') : null, $buildpacks), is_string(...)));
    }
}
