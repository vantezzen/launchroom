<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\Inputs\UpdateImportSourceData;
use App\Models\Imports\ImportSource;

/**
 * Keeps a source connected after its run, or lets its token go when the
 * run ends (docs/25 §2).
 */
final readonly class UpdateImportSource
{
    public function handle(ImportSource $source, UpdateImportSourceData $data): ImportSource
    {
        $source->forceFill(['keep' => $data->keep])->save();

        return $source;
    }
}
