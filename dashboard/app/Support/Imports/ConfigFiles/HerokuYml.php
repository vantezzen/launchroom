<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

/**
 * A Heroku `heroku.yml` (https://devcenter.heroku.com/articles/build-docker-images-heroku-yml):
 * Docker builds per process type (`build.docker`), build arguments
 * (`build.config`), the release command, the run commands per process
 * type and the add-ons of `setup`. Pure; ≤ 64 KiB with RepositoryYaml's
 * limits. Commands written as lists become one shell string.
 */
final readonly class HerokuYml
{
    public const string FILE = 'heroku.yml';

    public const int MAX_BYTES = 65536;

    /**
     * @param  array<string, string>  $dockerfiles  process type => Dockerfile path
     * @param  array<string, string>  $buildArgs  `build.config`
     * @param  array<string, string|null>  $run  process type => command (null: the image's own CMD)
     * @param  list<string>  $addons  `setup.addons` plans
     */
    public function __construct(
        public array $dockerfiles = [],
        public array $buildArgs = [],
        public ?string $release = null,
        public ?string $releaseImage = null,
        public array $run = [],
        public array $addons = [],
    ) {}

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $text): self
    {
        $data = RepositoryYaml::parse($text, self::FILE, self::MAX_BYTES);
        $build = RepositoryYaml::map($data, 'build');
        $dockerfiles = [];

        foreach (RepositoryYaml::map($build, 'docker') as $type => $path) {
            $path = is_array($path) ? RepositoryYaml::string($path, 'dockerfile') : (is_string($path) ? trim($path) : null);

            if (self::type((string) $type) && $path !== null && $path !== '' && strlen($path) <= 255) {
                $dockerfiles[(string) $type] = $path;
            }
        }

        $args = [];

        foreach (RepositoryYaml::map($build, 'config') as $key => $value) {
            if (is_scalar($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', (string) $key) === 1) {
                $args[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        $run = [];

        foreach (RepositoryYaml::map($data, 'run') as $type => $entry) {
            if (! self::type((string) $type)) {
                continue;
            }

            $run[(string) $type] = RepositoryYaml::command(is_array($entry) && ! array_is_list($entry) ? $entry['command'] ?? null : $entry);
        }

        $release = $data['release'] ?? null;
        $addons = [];

        foreach (RepositoryYaml::rows(RepositoryYaml::map($data, 'setup'), 'addons') as $addon) {
            $plan = RepositoryYaml::string($addon, 'plan');

            if ($plan !== null) {
                $addons[] = $plan;
            }
        }

        return new self(
            dockerfiles: $dockerfiles,
            buildArgs: $args,
            release: is_array($release) && ! array_is_list($release) ? RepositoryYaml::command($release['command'] ?? null) : RepositoryYaml::command($release),
            releaseImage: is_array($release) ? RepositoryYaml::string($release, 'image') : null,
            run: $run,
            addons: $addons,
        );
    }

    /** The Dockerfile a process type is built from: its own, else web's (Heroku reuses an image by `image:`). */
    public function dockerfile(string $type): ?string
    {
        return $this->dockerfiles[$type] ?? $this->dockerfiles['web'] ?? null;
    }

    private static function type(string $type): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,63}$/', $type) === 1;
    }
}
