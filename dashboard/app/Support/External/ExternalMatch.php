<?php

declare(strict_types=1);

namespace App\Support\External;

/**
 * One outside service found in a set of variables (D162): the preset, the
 * values of its fields, which variables of the app become references to
 * which rows of the node, and the variables that gave it away. Values stay
 * in memory: nothing serializes a match (the suggestions carry names only).
 */
final readonly class ExternalMatch
{
    /**
     * @param  array<string, string>  $fields  field key => value ('' in names-only matching)
     * @param  array<string, string>  $refs  the app's variable => the node's row it references
     * @param  list<string>  $evidence  the app's variables that mean this provider
     * @param  list<string>  $missing  required fields no variable filled
     */
    public function __construct(
        public ExternalPresetDefinition $preset,
        public array $fields,
        public array $refs,
        public array $evidence,
        public array $missing,
    ) {}

    public function complete(): bool
    {
        return $this->missing === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['preset' => $this->preset->id, 'fields' => array_keys($this->fields), 'refs' => $this->refs, 'evidence' => $this->evidence, 'missing' => $this->missing];
    }
}
