<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\Json\JsonDocuments;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Spatie\LaravelData\Data;

/**
 * For every model with JSON columns cast to Data objects (tests/Arch). Eloquent
 * turns such an object back into JSON far more often than it is saved, which
 * was 40 % of rendering a server's desired state:
 *
 * - reading `$deployment->plan` writes the object to JSON before returning
 *   the same object: here it is returned as it is;
 * - a save asks for all attributes at each of its steps and writes every
 *   object each time: here once, at the start;
 * - Postgres returns `jsonb` with other spacing and key order, so a column
 *   that was only read is compared by building both Data objects: here the
 *   JSON is compared. A stored value of an older shape counts as changed once.
 */
trait HasDataColumns
{
    /**
     * @param  string  $key
     */
    #[\Override]
    public function getAttributeValue($key): mixed
    {
        $object = $this->classCastCache[$key] ?? null;

        return $object instanceof BaseData || $object instanceof BaseDataCollectable ? $object : parent::getAttributeValue($key);
    }

    /**
     * @param  array{touch?: bool|null}  $options
     */
    #[\Override]
    public function save(array $options = []): bool
    {
        $this->mergeAttributesFromCachedCasts();
        $objects = $this->classCastCache;
        $written = $this->attributes;
        $this->classCastCache = [];

        try {
            return parent::save($options);
        } finally {
            // Code holding one of them keeps working on the same object,
            // unless something set the column during the save.
            foreach ($objects as $key => $object) {
                if (! isset($this->classCastCache[$key]) && ($this->attributes[$key] ?? null) === ($written[$key] ?? null)) {
                    $this->classCastCache[$key] = $object;
                }
            }
        }
    }

    /**
     * @param  string  $key
     */
    #[\Override]
    public function originalIsEquivalent($key): bool
    {
        $now = $this->attributes[$key] ?? null;
        $stored = $this->original[$key] ?? null;

        if (is_string($now) && is_string($stored) && $now !== $stored && is_subclass_of($this->getCasts()[$key] ?? '', Data::class)) {
            return JsonDocuments::same($now, $stored);
        }

        return parent::originalIsEquivalent($key);
    }
}
