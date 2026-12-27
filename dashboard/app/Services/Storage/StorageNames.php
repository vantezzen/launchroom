<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Exceptions\DomainRuleViolation;
use App\Models\Storage\Storage;
use Illuminate\Support\Str;

/** Names of a team's storages (D170): display only, unique among those that exist. */
final readonly class StorageNames
{
    /**
     * @throws DomainRuleViolation when it is empty or taken
     */
    public function available(int $teamId, string $name, ?Storage $except = null): string
    {
        $name = Str::squish($name);

        if ($name === '') {
            throw DomainRuleViolation::on('name', 'Give the storage a name.');
        }

        $taken = Storage::query()
            ->current()
            ->where('team_id', $teamId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except instanceof Storage, static fn ($query) => $query->whereKeyNot($except?->id))
            ->exists();

        return $taken ? throw DomainRuleViolation::on('name', "There is already a storage named {$name}.") : $name;
    }
}
