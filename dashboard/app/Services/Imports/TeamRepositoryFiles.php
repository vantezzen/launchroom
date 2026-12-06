<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Git\SourceRepository;
use App\Contracts\Imports\RepositoryFiles;
use App\Data\Imports\SourceGit;
use App\Exceptions\Git\RepositoryFileUnavailable;
use App\Models\Team;
use App\Services\Git\ConnectedRepositoryLookup;
use App\Services\Git\GitProviders;
use App\Support\Git\PublicRepositoryUrl;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Repository files for a reader, through the importing team's git
 * connections (docs/25 §2.3). Only repositories the team already reaches
 * are read; at most MAX_FILES files per discovery and MAX_BYTES each.
 * Failures are quiet: the reader then imports without the file and says so.
 */
final class TeamRepositoryFiles implements RepositoryFiles
{
    public const int MAX_BYTES = 1024 * 1024;

    public const int MAX_FILES = 200;

    /** Hosts of providers whose repositories are named `owner/name` without a URL. */
    private const array HOSTS = ['github' => 'github.com', 'gitlab' => 'gitlab.com', 'bitbucket' => 'bitbucket.org'];

    private int $reads = 0;

    public function __construct(
        private readonly ConnectedRepositoryLookup $lookup,
        private readonly GitProviders $providers,
        private readonly Team $team,
    ) {}

    public function read(SourceGit $git, string $path): ?string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($path === '' || str_contains('/'.$path.'/', '/../') || $this->reads >= self::MAX_FILES) {
            return null;
        }

        $url = str_contains($git->repository, '://')
            ? PublicRepositoryUrl::tryParse($git->repository)
            : (isset(self::HOSTS[strtolower($git->provider)]) ? PublicRepositoryUrl::tryParse('https://'.self::HOSTS[strtolower($git->provider)].'/'.trim($git->repository, '/')) : null);

        if (! $url instanceof PublicRepositoryUrl) {
            return null;
        }

        try {
            $repository = $this->lookup->find($this->team, $url);

            if (! $repository instanceof SourceRepository) {
                return null;
            }

            $ref = $repository->repositoryRef();
            $provider = $this->providers->for($ref->provider);
            $branch = $git->branch ?? $repository->repositoryDefaultBranch();

            if (! $provider->canReadFiles() || $branch === null) {
                return null;
            }

            $this->reads++;
            $content = $provider->fileAtRef($ref, $path, $branch);
        } catch (RepositoryFileUnavailable) {
            return null;
        } catch (Throwable $e) {
            Log::warning('Reading a repository file for an import failed', ['team' => $this->team->public_id, 'error' => $e::class]);

            return null;
        }

        return $content !== null && strlen($content) <= self::MAX_BYTES ? $content : null;
    }
}
