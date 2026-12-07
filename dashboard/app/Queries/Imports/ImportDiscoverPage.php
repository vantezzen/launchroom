<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\MissingScope;
use App\Data\Imports\Pages\ImportDiscoverPageData;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Models\Imports\ImportRun;
use App\Models\User;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\SourceGuide;

/**
 * Props of `imports/discover` (docs/25 §2.2): how far reading the source
 * got, a rate-limit pause, or why it stopped (a token that stopped working
 * asks for a new one).
 */
final readonly class ImportDiscoverPage
{
    public function __construct(
        private ImportRunHeader $header,
        private SourceReaderRegistry $readers,
    ) {}

    public function for(ImportRun $run, User $user): ImportDiscoverPageData
    {
        $discovery = $run->discovery;
        $failure = is_string($discovery['failure'] ?? null) ? SourceFailureReason::tryFrom($discovery['failure']) : null;
        $kind = ImportSourceKind::from($run->source_kind);

        return new ImportDiscoverPageData(
            run: $this->header->for($run, $user),
            phase: is_string($discovery['phase'] ?? null) ? DiscoveryPhase::tryFrom($discovery['phase']) : null,
            done: is_int($discovery['done'] ?? null) ? $discovery['done'] : 0,
            total: is_int($discovery['total'] ?? null) ? $discovery['total'] : null,
            resumeAt: $run->error === null ? $run->resume_at?->toIso8601ZuluString() : null,
            failure: $run->error === null ? null : ($failure ?? SourceFailureReason::UnexpectedResponse),
            error: $run->error,
            missingScopes: array_map(static fn (array $scope): MissingScope => new MissingScope($scope['scope'], $scope['reason']), $discovery['missing'] ?? []),
            reconnect: $run->error !== null && in_array($failure, [SourceFailureReason::Unauthorized, SourceFailureReason::MissingScope], true) && $run->source !== null && $kind->connectsWithToken(),
            option: SourceGuide::option($kind, $this->readers->supports($kind)),
        );
    }
}
