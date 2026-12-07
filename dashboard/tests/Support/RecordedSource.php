<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\DnsResolver;
use App\Contracts\Imports\DiscoveryProgress;
use App\Contracts\Imports\RepositoryFiles;
use App\Data\Imports\SourceGit;
use App\Enums\Imports\DiscoveryPhase;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Replays the recorded (Dokploy, Coolify) or documented (Railway) API
 * answers in tests/Fixtures/imports/<kind>/ by their manifest.json, so the
 * reader contract tests run against what the platforms really send
 * (docs/25 §9). Requests the manifest doesn't know answer 599 and are
 * listed in `$unmatched`; tests assert none.
 */
final class RecordedSource
{
    /** The address panels are reached at in tests (resolves to a public documentation address). */
    public const string DOKPLOY_URL = 'https://dokploy.example.test';

    public const string COOLIFY_URL = 'https://coolify.example.test';

    public const string CAPROVER_URL = 'https://captain.caprover.example.test';

    public const string PORTAINER_URL = 'https://portainer.example.test';

    /** @var list<string> */
    public array $unmatched = [];

    /** @var list<string> */
    public array $requests = [];

    /** @var array<string, Closure(Request): (PromiseInterface|null)> */
    private array $overrides = [];

    private function __construct(
        private readonly string $directory,
    ) {}

    public static function dokploy(): self
    {
        return new self(self::directory('dokploy'))->panel(self::DOKPLOY_URL.'/api');
    }

    public static function coolify(): self
    {
        return new self(self::directory('coolify'))->panel(self::COOLIFY_URL.'/api/v1');
    }

    /** The dev CapRover's recorded answers (dev/import-sources/caprover). */
    public static function caprover(): self
    {
        return new self(self::directory('caprover'))->panel(self::CAPROVER_URL.'/api/v2');
    }

    /** The dev Portainer's recorded answers (dev/import-sources/portainer). */
    public static function portainer(): self
    {
        return new self(self::directory('portainer'))->panel(self::PORTAINER_URL.'/api');
    }

    /**
     * Heroku's Platform API, answered from tests/Fixtures/imports/heroku/
     * (built from Heroku's documented shapes, see its README).
     */
    public static function heroku(): self
    {
        return new self(self::directory('heroku'))->panel('https://api.heroku.com');
    }

    /**
     * Render's REST API, answered from tests/Fixtures/imports/render/
     * (built from Render's documented shapes, see its README).
     */
    public static function render(): self
    {
        return new self(self::directory('render'))->panel('https://api.render.com/v1');
    }

    /**
     * Vercel's REST API, answered from tests/Fixtures/imports/vercel/
     * (built from Vercel's documented shapes, see its README).
     */
    public static function vercel(): self
    {
        return new self(self::directory('vercel'))->panel('https://api.vercel.com');
    }

    /**
     * Netlify's REST API, answered from tests/Fixtures/imports/netlify/
     * (built from Netlify's documented shapes, see its README).
     */
    public static function netlify(): self
    {
        return new self(self::directory('netlify'))->panel('https://api.netlify.com/api/v1');
    }

    /**
     * Fly.io's Machines API, answered from tests/Fixtures/imports/fly/
     * (built from Fly's documented shapes, see its README).
     */
    public static function fly(): self
    {
        return new self(self::directory('fly'))->panel('https://api.machines.dev');
    }

    /**
     * Supabase's Management API, answered from tests/Fixtures/imports/supabase/
     * (built from Supabase's documented shapes, see its README).
     */
    public static function supabase(): self
    {
        return new self(self::directory('supabase'))->panel('https://api.supabase.com');
    }

    /**
     * Repository files for readers that read config from git
     * (SourceConnection::$files): tests/Fixtures/imports/<kind>/repo/<owner>/<name>/<path>.
     * Every read is listed in `$reads`.
     */
    public static function repository(string $kind): RepositoryFiles
    {
        return new class(self::directory($kind).'/repo') implements RepositoryFiles
        {
            /** @var list<string> */
            public array $reads = [];

            public function __construct(private readonly string $root) {}

            public function read(SourceGit $git, string $path): ?string
            {
                $this->reads[] = $git->repository.':'.$path;
                $file = $this->root.'/'.$git->repository.'/'.$path;

                return str_contains($path, '..') || ! is_file($file) ? null : (string) file_get_contents($file);
            }
        };
    }

    public static function railway(): self
    {
        $source = new self(self::directory('railway'));
        $manifest = $source->manifest();

        Http::fake(function (Request $request) use ($source, $manifest) {
            $body = json_decode($request->body(), true);
            $body = is_array($body) ? $body : [];
            $operation = is_string($body['operationName'] ?? null) ? $body['operationName'] : '';
            $variables = is_array($body['variables'] ?? null) ? $body['variables'] : [];
            $source->requests[] = $operation;

            if (($override = $source->override($operation, $request)) instanceof PromiseInterface) {
                return $override;
            }

            foreach ($manifest as $entry) {
                if ($entry['operation'] === $operation && array_intersect_assoc($entry['variables'], $variables) === $entry['variables']) {
                    return Http::response((string) file_get_contents($source->directory.'/'.$entry['file']), 200, ['Content-Type' => 'application/json', 'X-RateLimit-Limit' => '1000', 'X-RateLimit-Remaining' => '990']);
                }
            }

            $source->unmatched[] = $operation.' '.json_encode($variables);

            return Http::response('', 599);
        });

        self::resolve(['backboard.railway.com']);

        return $source;
    }

    /**
     * Answers requests to `$match` (a path for panels, an operation for
     * Railway) with `$answer` instead of the fixture, or lets the fixture
     * answer when it returns null.
     *
     * @param  Closure(Request): (PromiseInterface|null)  $answer
     */
    public function answer(string $match, Closure $answer): self
    {
        $this->overrides[$match] = $answer;

        return $this;
    }

    /**
     * A fixture's decoded content, for tests that change one answer.
     *
     * @return array<array-key, mixed>
     */
    public function fixture(string $file): array
    {
        $decoded = json_decode((string) file_get_contents($this->directory.'/'.$file), true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : throw new RuntimeException("{$file} isn't a JSON object or list.");
    }

    /**
     * Every seeded value of a fixture directory that must never appear in
     * the inventory, a log or a prop: passwords, keys and secrets.
     *
     * @param  list<string>  $values
     */
    public static function secrets(array $values): Closure
    {
        return static function (string $text) use ($values): void {
            foreach ($values as $value) {
                expect(str_contains($text, $value))->toBeFalse("A secret value leaked: {$value}");
            }
        };
    }

    public static function progress(): DiscoveryProgress
    {
        return new class implements DiscoveryProgress
        {
            /** @var list<array{DiscoveryPhase, int, ?int}> */
            public array $reports = [];

            public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void
            {
                $this->reports[] = [$phase, $done, $total];
            }
        };
    }

    /**
     * @param  list<string>  $hosts
     */
    public static function resolve(array $hosts): void
    {
        app()->instance(DnsResolver::class, new readonly class($hosts) implements DnsResolver
        {
            /**
             * @param  list<string>  $hosts
             */
            public function __construct(private array $hosts) {}

            public function resolve(string $hostname): array
            {
                // 192.0.2.0/24 is reserved and refused; 93.184.216.34 is a public address that never gets a real request (Http::fake).
                return in_array($hostname, $this->hosts, true) ? ['93.184.216.34'] : [];
            }
        });
    }

    private function panel(string $base): self
    {
        $manifest = $this->manifest();

        Http::fake(function (Request $request) use ($base, $manifest) {
            $url = $request->url();
            $this->requests[] = $url;

            if (! str_starts_with($url, $base)) {
                $this->unmatched[] = $url;

                return Http::response('', 599);
            }

            [$path, $query] = $this->split(substr($url, strlen($base)));

            if (($override = $this->override($path, $request)) instanceof PromiseInterface) {
                return $override;
            }

            foreach ($manifest as $entry) {
                [$entryPath, $entryQuery] = $this->split($entry['path']);

                if ($entry['method'] === $request->method() && $entryPath === $path && $entryQuery === $query) {
                    $content = (string) file_get_contents($this->directory.'/'.$entry['file']);

                    // An entry may answer with another status (`"status": 403`) and headers.
                    $status = is_int($entry['status'] ?? null) ? $entry['status'] : 200;
                    $headers = is_array($entry['headers'] ?? null) ? $entry['headers'] : [];

                    return Http::response($content, $status, ['Content-Type' => str_ends_with($entry['file'], '.txt') ? 'text/plain' : 'application/json', ...$headers]);
                }
            }

            $this->unmatched[] = $request->method().' '.$path.($query === [] ? '' : '?'.http_build_query($query));

            return Http::response('', 599);
        });

        self::resolve([(string) parse_url($base, PHP_URL_HOST)]);

        return $this;
    }

    private function override(string $match, Request $request): ?PromiseInterface
    {
        return isset($this->overrides[$match]) ? ($this->overrides[$match])($request) : null;
    }

    /**
     * A path and its query as a sorted, decoded array (order and encoding don't matter).
     *
     * @return array{string, array<string, string>}
     */
    private function split(string $path): array
    {
        [$path, $query] = array_pad(explode('?', $path, 2), 2, '');
        $pairs = [];

        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[rawurldecode($name)] = rawurldecode(str_replace('+', ' ', $value));
        }

        ksort($pairs);

        return [rawurldecode($path), $pairs];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function manifest(): array
    {
        $decoded = json_decode((string) file_get_contents($this->directory.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_values(array_filter($decoded, is_array(...))) : [];
    }

    private static function directory(string $kind): string
    {
        return __DIR__.'/../Fixtures/imports/'.$kind;
    }
}
