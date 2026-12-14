<?php

declare(strict_types=1);

namespace App\Support\External;

/**
 * The signals that find a preset in a project's variables (D162): names
 * that mean it on their own, value prefixes under any name and URL host
 * suffixes. Each signal names the variable of the preset it fills.
 */
final readonly class ExternalDetectSpec
{
    /**
     * @param  list<string>  $keys
     * @param  list<array{variable: string, pattern: string}>  $values
     * @param  list<array{variable: string, suffix: string}>  $hosts
     */
    public function __construct(
        public array $keys = [],
        public array $values = [],
        public array $hosts = [],
    ) {}
}
