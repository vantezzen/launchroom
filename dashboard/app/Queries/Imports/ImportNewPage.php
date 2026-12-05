<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\Pages\ImportNewPageData;
use App\Data\Imports\Pages\ImportSourceData;
use App\Data\Imports\Pages\ImportSourceOptionData;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Models\User;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\SourceGuide;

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
            sources: array_values(ImportSource::query()->where('team_id', $team->id)->whereNotNull('token')->orderBy('label')->get()
                ->map(static fn (ImportSource $source): ImportSourceData => ImportSourceData::fromModel($source))->all()),
            canAllowPrivateNetwork: $user->is_instance_owner,
            hasServer: $this->servers->for($team) !== [],
        );
    }
}
