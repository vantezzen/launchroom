<?php

declare(strict_types=1);

namespace App\Queries\External;

use App\Models\Environment;
use App\Models\Service;
use App\Models\Variable;
use App\Support\External\ExternalPresetDefinition;

/**
 * One outside service found in a project's variables (D162), as the move
 * needs it: per lasting environment the field values and, per service,
 * which variables become references to which rows of the node. Values in
 * memory only; ExternalSuggestionData is what leaves the server.
 */
final readonly class ExternalSuggestion
{
    /**
     * @param  list<Service>  $services
     * @param  array<int, array{environment: Environment, fields: array<string, string>, refs: array<int, array<string, string>>, missing: list<string>, secrets: array<string, list<Variable>>}>  $environments  by environment id; `secrets`: the apps’ secret variables behind a field or row of the node
     */
    public function __construct(
        public string $id,
        public ExternalPresetDefinition $preset,
        public array $services,
        public array $environments,
    ) {}

    /**
     * The environments whose values are all there.
     *
     * @return list<Environment>
     */
    public function complete(): array
    {
        return array_values(array_map(
            static fn (array $entry): Environment => $entry['environment'],
            array_filter($this->environments, static fn (array $entry): bool => $entry['missing'] === []),
        ));
    }

    /**
     * The variables of a service that name it, in any environment.
     *
     * @return list<string>
     */
    public function keysOf(Service $service): array
    {
        $keys = [];

        foreach ($this->environments as $entry) {
            $keys = [...$keys, ...array_keys($entry['refs'][$service->id] ?? [])];
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'preset' => $this->preset->id, 'environments' => array_keys($this->environments)];
    }
}
