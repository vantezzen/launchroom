<?php

declare(strict_types=1);

namespace App\Support\External;

/**
 * One outcome of a preset's check (D162): when the answer has one of these
 * statuses (or "2xx") and these top-level JSON fields, the result.
 */
final readonly class ExternalCheckOutcome
{
    /**
     * @param  list<int|string>  $statuses  empty: any
     * @param  array<string, string>  $json
     */
    public function __construct(
        public array $statuses,
        public array $json,
        public bool $passed,
        public string $message,
    ) {}

    /**
     * @param  mixed  $body  the decoded JSON answer
     */
    public function matches(int $status, mixed $body): bool
    {
        if ($this->statuses !== [] && ! in_array(true, array_map(static fn (int|string $want): bool => is_int($want) ? $want === $status : intdiv($status, 100) === (int) $want[0], $this->statuses), true)) {
            return false;
        }

        return array_all($this->json, fn (string $value, $field): bool => is_array($body) && ($body[$field] ?? null) === $value);
    }
}
