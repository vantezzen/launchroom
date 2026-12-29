<?php

declare(strict_types=1);

namespace App\Data\Blueprints;

use Spatie\LaravelData\Data;

/**
 * A firewall exception a template brings, as its preview shows it (D137):
 * the rule, what the rule checks and the path below which it is off.
 */
final class BlueprintFirewallPreviewData extends Data
{
    public function __construct(
        /** Null: the content of POST requests to `path` isn't inspected (D190). */
        public ?int $rule,
        public string $path,
        /** The rule's CRS message: "Method is not allowed by policy". */
        public string $message,
    ) {}
}
