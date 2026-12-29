<?php

declare(strict_types=1);

namespace App\Data\Security;

use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * A firewall exception (docs/22 §6.4, docs/03 §13.3): a CRS detection rule,
 * optionally only below a path prefix and for one part of the request; or
 * with `body`, one exact address (`*` stands for one segment) whose POST
 * bodies aren't inspected (D190). AddWafExclusions checks that they fit.
 */
final class AddWafExclusionData extends Data
{
    /** Either grammar: WAF_PATH_PREFIX, or WAF_BODY_PATH with `body`. */
    public const string PATH = '#^/[A-Za-z0-9._~/*-]{0,127}$#D';

    public const string TARGET = '/^(?:(?:ARGS|REQUEST_COOKIES|REQUEST_HEADERS):[A-Za-z0-9_.-]{1,64}|ARGS_NAMES|REQUEST_COOKIES_NAMES|REQUEST_BODY|XML|FILES)$/D';

    public function __construct(
        #[Between(Limits::WAF_EXCLUDABLE_MIN, Limits::WAF_EXCLUDABLE_MAX)]
        public ?int $rule = null,
        #[Regex(self::PATH)]
        public ?string $path = null,
        #[Regex(self::TARGET)]
        public ?string $target = null,
        #[Max(200)]
        public ?string $note = null,
        public bool $body = false,
    ) {}
}
