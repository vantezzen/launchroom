<?php

declare(strict_types=1);

namespace App\Data\Previews;

use App\Data\Canvas\EnvironmentData;
use App\Data\Forms\NumberRangeData;
use App\Enums\Git\GitProviderKind;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\Previews\ForkPolicy;
use Spatie\LaravelData\Data;

/**
 * Project settings → Previews page props (docs/06 §5).
 */
final class PreviewSettingsData extends Data
{
    /**
     * @param  list<EnvironmentData>  $baseOptions
     * @param  list<PreviewServiceData>  $services
     * @param  list<int>  $hibernationIdleOptions
     * @param  list<string>  $protectionExceptions  path prefixes that pass without sign-in (webhooks, D128)
     */
    public function __construct(
        public bool $enabled,
        public ?string $baseEnvironmentId,
        /** The base actually used right now (configured, else staging, else production). */
        public ?string $effectiveBaseId,
        public ?string $targetBranches,
        public ?string $requiredLabel,
        public int $maxConcurrent,
        public NumberRangeData $maxConcurrentRange,
        public int $expiryDays,
        public NumberRangeData $expiryDaysRange,
        public ForkPolicy $forkPolicy,
        public bool $protection,
        public array $protectionExceptions,
        public bool $allowProductionClone,
        public bool $hasBypassSecret,
        public string $bypassHeader,
        public int $cloneLimitMb,
        public array $baseOptions,
        public array $services,
        public bool $canManage,
        /** Production as clone source needs an admin (owner/admin). */
        public bool $canAllowProductionClone,
        /** Hibernation of previews (docs/24 §2.2). */
        public bool $hibernation = true,
        public int $hibernationIdleMinutes = 30,
        public HibernationMode $hibernationMode = HibernationMode::WakeScreen,
        public array $hibernationIdleOptions = [],
        /** Where pull requests come from (GitHub, GitLab, Gitea); null: no service builds from a connected repository, so previews can't start (U31). */
        public ?GitProviderKind $pullRequestProvider = null,
    ) {}
}
