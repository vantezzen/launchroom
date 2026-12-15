<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * A runtime secret the app can't start without (protocol GeneratedSecret,
 * D86): Laravel's APP_KEY. GenerateDeclaredSecrets creates it once per
 * service and environment as `${{ secret(length[, encoding]) }}` when the
 * service has none.
 */
final class GeneratedSecret extends Data
{
    public const array ENCODINGS = ['alnum', 'base64', 'base64url', 'hex'];

    /**
     * The build-scoped secrets launchroomd's presets declare (Next.js's
     * server actions key, OD5). The report comes from a build server, so
     * any other key with `scope: build` (or `shared: service`) is ignored:
     * it would copy one environment's value into another.
     */
    public const array BUILD_SCOPED = ['NEXT_SERVER_ACTIONS_ENCRYPTION_KEY'];

    public function __construct(
        #[Regex(Grammar::ENV_NAME)]
        public string $name,
        /** Characters for alnum, random bytes for the other encodings. */
        #[Min(16), Max(128)]
        public int $length,
        #[In(self::ENCODINGS)]
        public string $encoding,
        /** Where it is used: runtime (null) or build (part of the build key). */
        #[In(['runtime', 'build'])]
        public ?string $scope = null,
        /** Which environments share one value: environment (null, D86) or service (build scope only, not fork previews). */
        #[In(['environment', 'service'])]
        public ?string $shared = null,
    ) {}

    /**
     * Whether launchroom acts on this declaration: runtime secrets are fresh
     * per environment whatever their name; build-scoped and service-shared
     * ones only for {@see BUILD_SCOPED}.
     */
    public function isTrusted(): bool
    {
        if ($this->scope !== 'build') {
            return $this->shared !== 'service';
        }

        return in_array($this->name, self::BUILD_SCOPED, true);
    }

    /**
     * The value expression stored on the variable, so copies to other
     * environments regenerate it (GeneratedValues::sole()).
     */
    public function expression(): string
    {
        return $this->encoding === 'alnum'
            ? "\${{ secret({$this->length}) }}"
            : "\${{ secret({$this->length}, \"{$this->encoding}\") }}";
    }
}
