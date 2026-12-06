<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Netlify;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SourceReader;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\NetlifyHeaders;
use App\Support\Imports\ConfigFiles\NetlifyRedirects;
use App\Support\Imports\ConfigFiles\NetlifyToml;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;

/**
 * Reads Netlify (docs/25 §2.3, research 02 §2) through its REST API with a
 * personal access token, which reaches every team of its user.
 * `SourceConnection::$scope` limits it to one team (id or slug). Discovery
 * reads site by site (NetlifyDiscovery); Netlify's rate limit pauses it
 * with the sites read so far as the checkpoint.
 */
final readonly class NetlifyReader implements ReadsRepositoryFiles, SourceReader
{
    /** Hosts in a value that mean "still at Netlify". */
    public const array SOURCE_HOSTS = [NetlifySite::GENERATED_SUFFIX];

    public function __construct(
        private NetlifyApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::Netlify;
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $user = $this->api->get($connection, '/user') ?? [];
        $accounts = $this->discovery($connection, new SealedValues)->accounts();

        if ($accounts === []) {
            throw SourceReaderFailed::missingScopes(
                $connection->scope === null ? 'This Netlify token reaches no team.' : 'This Netlify token doesn’t reach the chosen team.',
                [new MissingScope('team', 'Create the token with a user of that team; for a SAML team, allow access to it when you create the token.')],
            );
        }

        $name = count($accounts) === 1 ? $accounts[0]['name'] : (is_string($user['full_name'] ?? null) && $user['full_name'] !== '' ? $user['full_name'] : (is_string($user['email'] ?? null) ? $user['email'] : 'Netlify'));

        return new SourceAccount(
            name: $name,
            scope: count($accounts) === 1 ? $accounts[0]['id'] : $connection->scope,
            scopes: array_map(static fn (array $account): string => 'Team '.$account['name'], $accounts),
        );
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $discovery = $this->discovery($connection, $values, $progress, $checkpoint instanceof DiscoveryCheckpoint ? $checkpoint->state : []);

        try {
            $discovery->run();
        } catch (SourceReaderFailed $e) {
            if ($e->reason === SourceFailureReason::RateLimited && $e->retryAt instanceof CarbonImmutable) {
                return DiscoveryResult::paused(new DiscoveryCheckpoint($discovery->state, $discovery->done(), $discovery->total()), $e->retryAt);
            }

            throw $e;
        }

        $accounts = $discovery->accounts();

        return DiscoveryResult::complete(new SourceInventory(
            source: ImportSourceKind::Netlify,
            account: count($accounts) === 1 ? $accounts[0]['name'] : 'Netlify',
            readAt: CarbonImmutable::now()->toIso8601String(),
            projects: $discovery->projects(),
            sourceHosts: self::SOURCE_HOSTS,
            warnings: $discovery->warnings(),
        ));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function discovery(SourceConnection $connection, SealedValues $values, ?DiscoveryProgress $progress = null, array $state = []): NetlifyDiscovery
    {
        return new NetlifyDiscovery($this->api, $connection, $values, $progress ?? new class implements DiscoveryProgress
        {
            public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void {}
        }, $state);
    }

    /** Folders a `_redirects` or `_headers` file may sit in when the publish folder isn't known yet. */
    public const array CONFIG_FOLDERS = ['public', 'static', 'dist', 'build', 'out', '_site'];

    public function repositoryFiles(SourceService $service): array
    {
        $base = trim($service->git->rootDirectory ?? '', '/');
        $path = static fn (string $file): string => ltrim($base.'/'.$file, '/');
        $files = [$path(NetlifyToml::FILE)];

        foreach (self::CONFIG_FOLDERS as $folder) {
            $files[] = $path($folder.'/'.NetlifyRedirects::FILE);
            $files[] = $path($folder.'/'.NetlifyHeaders::FILE);
        }

        return $files;
    }

    /**
     * netlify.toml, `_redirects` and `_headers` of a picked repository: what
     * discovery would have read with them (the publish folder first), for
     * the site's service.
     */
    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void
    {
        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    if ($service->ref !== $serviceRef) {
                        continue;
                    }

                    $base = trim($service->git->rootDirectory ?? '', '/');
                    $path = static fn (string $file): string => ltrim($base.'/'.$file, '/');
                    $config = null;

                    try {
                        $config = isset($files[$path(NetlifyToml::FILE)]) ? NetlifyToml::parse($files[$path(NetlifyToml::FILE)]) : null;
                    } catch (ConfigFileInvalid $e) {
                        $inventory->warnings[] = "{$service->name}: {$e->getMessage()}";
                    }

                    $publish = trim($config?->publishDirectory() ?? '', '/');
                    $redirects = [];
                    $headers = [];

                    foreach (array_values(array_unique(array_filter([$publish, ...self::CONFIG_FOLDERS], static fn (string $folder): bool => $folder !== '' && ! str_contains($folder, '..')))) as $folder) {
                        try {
                            $content = $redirects === [] ? ($files[$path($folder.'/'.NetlifyRedirects::FILE)] ?? null) : null;
                            $redirects = $content === null ? $redirects : NetlifyRedirects::parse($content);
                            $content = $headers === [] ? ($files[$path($folder.'/'.NetlifyHeaders::FILE)] ?? null) : null;
                            $headers = $content === null ? $headers : NetlifyHeaders::parse($content);
                        } catch (ConfigFileInvalid $e) {
                            $inventory->warnings[] = "{$service->name}: {$e->getMessage()}";
                        }
                    }

                    // Netlify applies _redirects before the netlify.toml rules.
                    new NetlifySite($values)->applyConfig($environment, $service, $config, [...$redirects, ...$config->redirects ?? []], [...$headers, ...$config->headers ?? []]);
                }
            }
        }
    }
}
