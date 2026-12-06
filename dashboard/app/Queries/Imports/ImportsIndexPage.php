<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\Pages\ImportRunSummaryData;
use App\Data\Imports\Pages\ImportsIndexPageData;
use App\Data\Imports\Pages\ImportSourceData;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;

/**
 * Props of `imports/index`: the team's imports, newest first, and the
 * sources it kept connected.
 */
final class ImportsIndexPage
{
    private const int LIMIT = 50;

    public function for(Team $team): ImportsIndexPageData
    {
        $runs = ImportRun::query()->where('team_id', $team->id)->latest('id')->limit(self::LIMIT)->get();
        $sources = ImportSource::query()->where('team_id', $team->id)->whereNotNull('token')->orderBy('label')->get();

        return new ImportsIndexPageData(
            teamId: $team->public_id,
            runs: array_values($runs->map(static fn (ImportRun $run): ImportRunSummaryData => self::summary($run))->all()),
            sources: array_values($sources->map(static fn (ImportSource $source): ImportSourceData => ImportSourceData::fromModel($source))->all()),
        );
    }

    public static function summary(ImportRun $run): ImportRunSummaryData
    {
        return new ImportRunSummaryData(
            id: $run->public_id,
            status: $run->status,
            finished: ! $run->status->isOpen(),
            sourceKind: ImportSourceKind::from($run->source_kind),
            sourceLabel: $run->source_label,
            projectsTotal: $run->projects_total,
            projectsReady: $run->projects_ready,
            createdAt: $run->created_at?->toIso8601ZuluString() ?? '',
            startedAt: $run->started_at?->toIso8601ZuluString(),
            finishedAt: $run->finished_at?->toIso8601ZuluString(),
            href: route('imports.show', $run),
        );
    }
}
