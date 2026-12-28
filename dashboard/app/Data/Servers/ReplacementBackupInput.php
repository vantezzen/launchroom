<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Support\PublicId;
use Spatie\LaravelData\Data;

/** POST servers/{server}/replace/backup: restore the backup instead of waiting for archived changes. */
final class ReplacementBackupInput extends Data
{
    public function __construct(
        public string $instance,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['instance' => ['required', 'string', 'regex:'.PublicId::regex('sin')]];
    }
}
