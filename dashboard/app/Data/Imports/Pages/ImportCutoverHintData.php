<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * What to do at the source before the last copy (docs/25 §6.5), with the
 * source's own commands filled in for the imported apps.
 */
final class ImportCutoverHintData extends Data
{
    /**
     * @param  list<string>  $commands  run at the source, one each
     */
    public function __construct(
        public string $text,
        public array $commands,
    ) {}
}
