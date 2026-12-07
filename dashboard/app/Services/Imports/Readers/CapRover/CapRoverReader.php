<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\CapRover;

use App\Contracts\Imports\DiscoveryProgress;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceBuild;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\ImportRepositoryFiles;
use App\Services\Imports\Readers\ReadsRepositoryFiles;
use App\Services\Imports\Readers\SignsIn;
use App\Services\Imports\Readers\SourceReader;
use App\Services\Imports\Readers\Support\SourceValues as V;
use App\Support\Imports\ConfigFiles\CaptainDefinition;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use SensitiveParameter;

/**
 * Reads a CapRover instance (docs/25 §2.4). CapRover has no API keys: the
 * user enters the dashboard password (and a two-factor code when it is
 * on) once, launchroom signs in and keeps only the session (480 hours),
 * never the password (SignsIn). Verify and discovery read with the
 * session.
 *
 * Apps built from a repository are built with their `captain-definition`,
 * read from the repository when the team's git connections reach it, or
 * after the user picks the repository.
 */
final readonly class CapRoverReader implements ReadsRepositoryFiles, SignsIn, SourceReader
{
    /**
     * `SourceGit::$provider` of an app CapRover names no repository for
     * (deployed from an upload or the CLI): the planner asks to pick it.
     */
    public const string PROVIDER = ImportSourceKind::CapRover->value;

    public const string DEFINITION = CaptainDefinition::FILE;

    public function __construct(
        private CapRoverApi $api,
    ) {}

    public function kind(): ImportSourceKind
    {
        return ImportSourceKind::CapRover;
    }

    public function signIn(SourceConnection $connection, #[SensitiveParameter] ?string $code = null): string
    {
        return $this->api->login($connection, $code);
    }

    public function verify(SourceConnection $connection): SourceAccount
    {
        $info = $this->api->get($connection, '/user/system/info') ?? [];

        if (! array_key_exists('rootDomain', $info)) {
            throw new SourceReaderFailed(SourceFailureReason::UnexpectedResponse, 'The address answered, but not like CapRover’s API. Enter the address you open the CapRover dashboard at.');
        }

        return new SourceAccount(name: V::string($info, 'rootDomain') ?? 'CapRover');
    }

    public function discover(SourceConnection $connection, SealedValues $values, DiscoveryProgress $progress, ?DiscoveryCheckpoint $checkpoint = null): DiscoveryResult
    {
        $info = $this->api->get($connection, '/user/system/info') ?? [];
        $inventory = new CapRoverDiscovery($this->api, $connection, $values, $progress)->run(V::string($info, 'rootDomain') ?? 'CapRover');
        // Apps whose repository the team reaches: their captain-definition now; the others once the user picks the repository.
        ImportRepositoryFiles::duringDiscovery($this, $connection, $inventory, $values, static fn (SourceService $service): string => $service->ref);

        return DiscoveryResult::complete($inventory);
    }

    public function repositoryFiles(SourceService $service): array
    {
        if (! $service->git instanceof SourceGit) {
            return [];
        }

        $root = trim($service->git->rootDirectory, '/');

        return [($root === '' ? '' : $root.'/').self::DEFINITION];
    }

    public function applyRepositoryFiles(SourceInventory $inventory, SealedValues $values, string $serviceRef, array $files): void
    {
        $text = array_values($files)[0] ?? null;

        if ($text === null) {
            return;
        }

        try {
            $definition = CaptainDefinition::parse($text);
        } catch (ConfigFileInvalid $e) {
            $inventory->warnings[] = $e->getMessage();
            $inventory->warnings = array_values(array_unique($inventory->warnings));

            return;
        }

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    if ($service->ref === $serviceRef) {
                        $this->apply($service, $definition);
                    }
                }
            }
        }
    }

    private function apply(SourceService $service, CaptainDefinition $definition): void
    {
        $notes = [
            'inline' => 'Its captain-definition carries the Dockerfile inline (dockerfileLines). Commit it as a Dockerfile; until then launchroom detects how to build it.',
            'template' => "CapRover generated its Dockerfile from the template {$definition->templateId}; launchroom detects how to build it instead.",
        ];
        // A second pick replaces what the first one said.
        $service->unsupported = array_values(array_filter($service->unsupported, static fn (SourceUnsupported $note): bool => ! in_array($note->detail, $notes, true) && ! str_starts_with($note->detail, 'CapRover generated its Dockerfile from the template')));

        if ($definition->imageName !== null) {
            $service->kind = SourceServiceKind::Image;
            $service->image = new SourceImage($definition->imageName);
            $service->git = null;
            $service->build = null;

            return;
        }

        if ($definition->dockerfile !== null) {
            $service->build = new SourceBuild(SourceBuilder::Dockerfile, dockerfile: $definition->dockerfile);

            return;
        }

        $service->build = new SourceBuild(SourceBuilder::Auto);

        if ($definition->inlineDockerfile) {
            $service->unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, $notes['inline']);
        } elseif ($definition->templateId !== null) {
            $service->unsupported[] = new SourceUnsupported(UnsupportedFeature::Other, $notes['template']);
        }
    }
}
