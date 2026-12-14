<?php

declare(strict_types=1);

namespace App\Data\External;

use App\Enums\ConnectionStyle;
use Spatie\LaravelData\Data;

/**
 * What a connection in one style injects (D159): the variable names only.
 */
final class ExternalStyleData extends Data
{
    /**
     * @param  list<string>  $keys
     */
    public function __construct(
        public ConnectionStyle $style,
        public array $keys,
    ) {}
}
