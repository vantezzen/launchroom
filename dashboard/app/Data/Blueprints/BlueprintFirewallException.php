<?php

declare(strict_types=1);

namespace App\Data\Blueprints;

use Spatie\LaravelData\Data;

/**
 * A web firewall exception a template brings for one of its services
 * (D137, docs/22 §6.4): one detection rule skipped below a path prefix.
 * Without a rule, the POST bodies of one exact address aren't inspected
 * (D190). Applied like an exception added by hand, with the origin "template".
 */
final class BlueprintFirewallException extends Data
{
    public function __construct(
        public ?int $rule,
        public string $path,
    ) {}
}
