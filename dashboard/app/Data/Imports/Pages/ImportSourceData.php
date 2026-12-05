<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportSource;
use Spatie\LaravelData\Data;

/**
 * A connected source as the import pages show it. Never the token: only
 * whether one is still stored.
 */
final class ImportSourceData extends Data
{
    public function __construct(
        public string $id,
        public ImportSourceKind $kind,
        public string $label,
        public ?string $account,
        public ?string $baseUrl,
        /** Stays connected after the run (else its token is deleted when the run ends). */
        public bool $keep,
        /** The token is still stored. */
        public bool $connected,
        public bool $allowPrivateNetwork,
        public ?string $verifiedAt,
        public ?string $lastError,
    ) {}

    public static function fromModel(ImportSource $source): self
    {
        return new self(
            id: $source->public_id,
            kind: $source->kind,
            label: $source->label,
            account: $source->account,
            baseUrl: $source->base_url,
            keep: $source->keep,
            connected: $source->hasToken(),
            allowPrivateNetwork: $source->allow_private_network,
            verifiedAt: $source->verified_at?->toIso8601ZuluString(),
            lastError: $source->last_error,
        );
    }
}
