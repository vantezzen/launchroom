<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Netlify;

use App\Data\Imports\SourceVariable;
use App\Services\Imports\Readers\Support\SourceValues;
use App\Support\Imports\SealedValues;

/**
 * Netlify's variables (`GET /accounts/{id}/env`) by deploy context
 * (docs/25 §2.3): the `production` value (else `all`) for production, a
 * `deploy-preview` value that differs as a preview value. Branch deploy
 * and `dev` values are only listed for notes. A secret variable's values
 * can't be read back except in the `dev` context, so it is unreadable.
 * Values are sealed as they are read.
 */
final readonly class NetlifyVariables
{
    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return array{production: list<SourceVariable>, preview: list<SourceVariable>, branch: list<string>, development: list<string>}
     */
    public function read(array $rows): array
    {
        $production = [];
        $preview = [];
        $branch = [];
        $development = [];

        foreach ($rows as $row) {
            $key = SourceValues::string($row, 'key');

            if ($key === null) {
                continue;
            }

            $secret = SourceValues::bool($row, 'is_secret');
            $contexts = [];

            foreach (SourceValues::rows($row, 'values') as $value) {
                $context = SourceValues::string($value, 'context') ?? 'all';
                $contexts[$context === 'branch' ? 'branch:'.(SourceValues::string($value, 'context_parameter') ?? '') : $context] = is_string($value['value'] ?? null) ? $value['value'] : null;
            }

            $main = array_key_exists('production', $contexts) ? $contexts['production'] : ($contexts['all'] ?? null);
            $hasMain = array_key_exists('production', $contexts) || array_key_exists('all', $contexts);

            if ($hasMain) {
                $production[] = $this->variable($key, $main, $secret, false);
            }

            if (array_key_exists('deploy-preview', $contexts) && ($secret || ! $hasMain || $contexts['deploy-preview'] !== $main)) {
                $preview[] = $this->variable($key, $contexts['deploy-preview'], $secret, true);
            }

            if (array_key_exists('branch-deploy', $contexts) || array_any(array_keys($contexts), static fn (string $context): bool => str_starts_with($context, 'branch:'))) {
                $branch[] = $key;
            }

            if (array_key_exists('dev', $contexts) && ! $hasMain) {
                $development[] = $key;
            }
        }

        return ['production' => $production, 'preview' => $preview, 'branch' => $branch, 'development' => $development];
    }

    private function variable(string $key, ?string $value, bool $secret, bool $preview): SourceVariable
    {
        $readable = ! $secret && $value !== null;

        return new SourceVariable(
            key: $key,
            value: $readable ? $this->values->seal($value) : null,
            readable: $readable,
            secret: $secret,
            preview: $preview,
        );
    }
}
