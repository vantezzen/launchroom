<?php

declare(strict_types=1);

namespace App\Data\Previews;

use App\Data\Attributes\PublicIdOf;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\Previews\ForkPolicy;
use App\Support\Hibernation\WakeDuration;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Project settings → Previews (docs/06 §5).
 */
final class PreviewSettingsInput extends Data
{
    /**
     * @param  list<string>|Optional  $protectionExceptions
     */
    public function __construct(
        public bool $enabled,
        /** Null: staging if it exists, else production. */
        #[PublicIdOf('env')]
        public ?string $baseEnvironmentId,
        /** Comma-separated globs of target branches, e.g. "main, release/*"; empty = any. */
        #[Max(255), Regex('/^[A-Za-z0-9._\/*?,\- ]*$/D')]
        public ?string $targetBranches,
        #[Max(50)]
        public ?string $requiredLabel,
        #[Min(1), Max(50)]
        public int $maxConcurrent,
        /** Days without new commits before a preview is removed; 0 = never. */
        #[Min(0), Max(90)]
        public int $expiryDays,
        public ForkPolicy $forkPolicy,
        public bool $protection,
        /** Admins only: allow production databases as clone sources (PII). */
        public bool $allowProductionClone,
        /** Previews hibernate while nobody opens them (docs/24 §2.2); omitted: unchanged. */
        public bool|Optional $hibernation = new Optional,
        #[In(WakeDuration::IDLE_OPTIONS)]
        public int|Optional $hibernationIdleMinutes = new Optional,
        #[In([HibernationMode::WakeScreen->value, HibernationMode::Hold->value])]
        public HibernationMode|Optional $hibernationMode = new Optional,
        /** Path prefixes that skip the sign-in (webhooks, D128); checked by RouteRules. */
        public array|Optional $protectionExceptions = new Optional,
    ) {}
}
