<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\Pages\ImportDockerHostData;
use App\Data\Imports\Pages\ImportNewPageData;
use App\Data\Imports\Pages\ImportSourceData;
use App\Data\Imports\Pages\ImportSourceOptionData;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\ServerStatus;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\Readers\DockerHost\DockerHostReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\SourceGuide;
use App\Support\InstallCommands;

/**
 * Props of `imports/new` (docs/25 §6.3 Source and Connect): every platform
 * as a tile (those with a reader first), the sources kept connected, and
 * whether a run could start (a server runs apps).
 */
final readonly class ImportNewPage
{
    public function __construct(
        private SourceReaderRegistry $readers,
        private ImportServers $servers,
    ) {}

    public function for(Team $team, User $user, ?ImportSourceKind $selected): ImportNewPageData
    {
        $kinds = ImportSourceKind::cases();
        usort($kinds, fn (ImportSourceKind $a, ImportSourceKind $b): int => (int) $this->readers->supports($b) <=> (int) $this->readers->supports($a));

        return new ImportNewPageData(
            teamId: $team->public_id,
            options: array_map(fn (ImportSourceKind $kind): ImportSourceOptionData => SourceGuide::option($kind, $this->readers->supports($kind)), $kinds),
            selected: $selected,
            sources: array_values(ImportSource::query()->where('team_id', $team->id)->whereNotNull('token')->where('kind', '!=', ImportSourceKind::DockerHost)->orderBy('label')->get()
                ->map(static fn (ImportSource $source): ImportSourceData => ImportSourceData::fromModel($source))->all()),
            canAllowPrivateNetwork: $user->is_instance_owner,
            hasServer: $this->servers->for($team) !== [],
            dockerHosts: $selected === ImportSourceKind::DockerHost ? $this->dockerHosts($team) : [],
        );
    }

    /**
     * @return list<ImportDockerHostData>
     */
    private function dockerHosts(Team $team): array
    {
        return array_values($team->servers()->whereNull('revoked_at')->orderByDesc('is_control_plane')->orderBy('name')->get()
            ->map(static fn (Server $server): ImportDockerHostData => new ImportDockerHostData(
                id: $server->public_id,
                name: $server->name,
                online: $server->status === ServerStatus::Online,
                allowedUntil: DockerHostReader::allowedUntil($server)?->toIso8601String(),
                command: InstallCommands::hostInspection($server->is_control_plane, rtrim(config()->string('app.url'), '/')),
                controlPlane: $server->is_control_plane,
            ))->all());
    }
}
