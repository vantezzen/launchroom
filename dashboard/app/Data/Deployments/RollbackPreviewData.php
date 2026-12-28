<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use App\Data\Specs\ChangeItem;
use Spatie\LaravelData\Data;

/**
 * What a rollback changes, for its dialog (D118, D176). Names only, never
 * values.
 */
final class RollbackPreviewData extends Data
{
    /**
     * @param  list<ChangeItem>  $items
     * @param  list<string>  $secrets  secrets that go back to an earlier value
     */
    public function __construct(
        public array $items,
        public array $secrets,
        public bool $pausesAutoDeploy,
    ) {}
}
