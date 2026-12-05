<?php

declare(strict_types=1);

namespace App\Support\Imports;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use SensitiveParameter;

/**
 * Every value an import read from its source (variable values, database
 * passwords, connection URLs, file contents, Compose files) and every value
 * a user pasted for it, kept apart from the inventory and the plan (docs/25
 * §7). The inventory and the plan only hold refs (`v12`) into this vault,
 * so both can be stored, logged, broadcast and turned into Inertia props
 * without ever carrying a value.
 *
 * The vault itself never serializes its values: JSON gives a count,
 * var_dump the refs, PHP serialization throws. {@see export()} is the one
 * way out, for App\Services\Imports\ImportVault, which seals it per run.
 */
final class SealedValues implements JsonSerializable
{
    public const string REF_PATTERN = '/^v[1-9][0-9]{0,8}$/D';

    /** @var array<string, string> */
    private array $values = [];

    private int $last = 0;

    /**
     * @param  array<string, string>  $values  ref => value, as {@see export()} gave them
     */
    public function __construct(#[SensitiveParameter] array $values = [])
    {
        foreach ($values as $ref => $value) {
            $this->put((string) $ref, $value);
        }
    }

    /** Keeps $value and returns its new ref. */
    public function seal(#[SensitiveParameter] string $value): string
    {
        $ref = 'v'.(++$this->last);
        $this->values[$ref] = $value;

        return $ref;
    }

    /**
     * Keeps $value under a ref given before (a stored vault being read back).
     *
     * @throws InvalidArgumentException
     */
    public function put(string $ref, #[SensitiveParameter] string $value): void
    {
        if (preg_match(self::REF_PATTERN, $ref) !== 1) {
            throw new InvalidArgumentException('Not a value ref.');
        }

        $this->values[$ref] = $value;
        $this->last = max($this->last, (int) substr($ref, 1));
    }

    public function reveal(?string $ref): ?string
    {
        return $ref === null ? null : $this->values[$ref] ?? null;
    }

    public function has(?string $ref): bool
    {
        return $ref !== null && isset($this->values[$ref]);
    }

    /**
     * @return list<string>
     */
    public function refs(): array
    {
        return array_keys($this->values);
    }

    /** A copy that values sealed later don't reach (the planner adds derived values to its own). */
    public function copy(): self
    {
        $copy = new self;
        $copy->values = $this->values;
        $copy->last = $this->last;

        return $copy;
    }

    /**
     * Every value by ref, to be sealed. Never pass the result anywhere else.
     *
     * @return array<string, string>
     */
    public function export(): array
    {
        return $this->values;
    }

    /**
     * @return array{values: int}
     */
    public function jsonSerialize(): array
    {
        return ['values' => count($this->values)];
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return array_fill_keys($this->refs(), '[redacted]');
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Import values cannot be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Import values cannot be unserialized.');
    }
}
