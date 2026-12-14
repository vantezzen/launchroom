<?php

declare(strict_types=1);

namespace App\Support\External;

use SensitiveParameter;

/**
 * How an email preset's SMTP rows follow from its variables (D162): each
 * part is a literal or one `{VARIABLE}`. `builtin: ses` derives the host
 * from the region and converts the IAM secret into the SMTP password.
 */
final readonly class ExternalSmtpTemplate
{
    public function __construct(
        public ?string $builtin = null,
        public string $host = '',
        public string $port = '587',
        public string $username = '',
        public string $password = '',
    ) {}

    public function isSes(): bool
    {
        return $this->builtin === 'ses';
    }

    /** A fixed host: the provider's own server. */
    public function hasFixedHost(): bool
    {
        return $this->isSes() || self::variableOf($this->host) === null;
    }

    /** The variable a part is, when it is exactly `{VARIABLE}`. */
    public static function variableOf(string $part): ?string
    {
        return preg_match('/^\{([A-Z][A-Z0-9_]*)\}$/D', $part, $match) === 1 ? $match[1] : null;
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function render(string $part, #[SensitiveParameter] array $values): string
    {
        $variable = self::variableOf($part);

        return $variable === null ? $part : ($values[$variable] ?? '');
    }
}
