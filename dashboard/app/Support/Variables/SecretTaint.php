<?php

declare(strict_types=1);

namespace App\Support\Variables;

use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;
use App\Enums\VariableExposure;
use App\Enums\VariableType;
use Closure;

/**
 * Which variables carry a secret (docs/06 §3.3, docs/09 R12/R15): a secret
 * itself, or a config value that references one, directly or through other
 * references (`NEXT_PUBLIC_DSN=${{DATABASE_URL}}` where `DATABASE_URL` embeds
 * `${{postgres.PASSWORD}}`). Resolution embeds the secret's value, so a
 * tainted value must be treated like a secret: never inlined into a browser
 * bundle, never a Docker build arg, always masked in logs.
 *
 * Works on metadata only (types and the stored `references` of each
 * VariableSpec, in EnvironmentSpec::variablesInPrecedence order), so no value
 * is decrypted to decide.
 */
final class SecretTaint
{
    /** @var array<string, ?string> "scope\0key" => the secret it reaches ("scope.KEY"), null when clean */
    private array $memo = [];

    /**
     * @param  array<string, array<string, array{secret: bool, references: list<string>}>>  $scopes  scope => key => metadata
     */
    public function __construct(
        private readonly array $scopes,
    ) {}

    /**
     * @param  array<string, EnvironmentSpec>  $baseSpecs  shared preview services (service public id => the base environment's applied spec):
     *                                                     references to them resolve to the base instance, so a key is tainted when it is
     *                                                     tainted in either environment
     * @param  (Closure(VariableSpec): bool)|null  $isSecret  which variables count as a secret (default: the secret type)
     */
    public static function fromSpec(EnvironmentSpec $spec, array $baseSpecs = [], ?Closure $isSecret = null): self
    {
        $isSecret ??= static fn (VariableSpec $variable): bool => $variable->type === VariableType::Secret;
        $meta = static fn (VariableSpec $variable): array => ['secret' => $isSecret($variable), 'references' => $variable->references];

        $shared = [];

        foreach ($spec->sharedVariables as $variable) {
            $shared[$variable->key] = $meta($variable);
        }

        $scopes = [VariableResolver::SHARED => $shared];

        foreach ($spec->services as $service) {
            $values = [];

            $parent = $spec->parentOf($service);

            foreach ($spec->variablesInPrecedence($service) as $variable) {
                // Inherited app variables resolve in the app's scope (docs/06 §3.2).
                $values[$variable->key] = $parent instanceof ServiceSpec && $spec->isInheritedVariable($service, $variable)
                    ? ['secret' => $isSecret($variable), 'references' => [$parent->slug.'.'.$variable->key]]
                    : $meta($variable);
            }

            $scopes[$service->slug] = $values;
        }

        foreach ($baseSpecs as $serviceId => $baseSpec) {
            $service = $spec->service($serviceId);

            if (! $service instanceof ServiceSpec) {
                continue;
            }

            $base = self::fromSpec($baseSpec, [], $isSecret);

            foreach (array_keys($base->scopes[$service->slug] ?? []) as $key) {
                $key = (string) $key;
                $own = $scopes[$service->slug][$key] ?? ['secret' => false, 'references' => []];
                $scopes[$service->slug][$key] = ['secret' => $own['secret'] || $base->isTainted($service->slug, $key), 'references' => $own['references']];
            }
        }

        return new self($scopes);
    }

    public function isTainted(string $scope, string $key): bool
    {
        return $this->source($scope, $key) !== null;
    }

    /**
     * The secret $scope.$key is or reaches ("scope.KEY"), or null.
     */
    public function source(string $scope, string $key): ?string
    {
        return $this->visit($scope, $key);
    }

    /**
     * Keys of $scope whose value is or embeds a secret.
     *
     * @return list<string>
     */
    public function taintedKeys(string $scope): array
    {
        $keys = [];

        foreach (array_keys($this->scopes[$scope] ?? []) as $key) {
            if ($this->isTainted($scope, (string) $key)) {
                $keys[] = (string) $key;
            }
        }

        sort($keys);

        return $keys;
    }

    /**
     * Every "scope.KEY" $scope.$key depends on, itself included.
     *
     * @return list<string>
     */
    public function closure(string $scope, string $key): array
    {
        $seen = [];
        $stack = [[$scope, $key]];

        while ($stack !== []) {
            [$s, $k] = array_pop($stack);
            $id = "{$s}.{$k}";

            if (isset($seen[$id]) || ! isset($this->scopes[$s][$k])) {
                continue;
            }

            $seen[$id] = true;

            foreach ($this->scopes[$s][$k]['references'] as $reference) {
                $stack[] = $this->target($s, $reference);
            }
        }

        return array_keys($seen);
    }

    /**
     * Browser-inlined variables (NEXT_PUBLIC_*, VITE_*, …) that carry a
     * secret: one error per variable (names only).
     *
     * @param  list<string>|null  $only  scopes to check (null: every service scope)
     * @return list<ReferenceError>
     */
    public function publicExposures(?array $only = null): array
    {
        $problems = [];

        foreach ($this->scopes as $scope => $variables) {
            if ($scope === VariableResolver::SHARED || ($only !== null && ! in_array($scope, $only, true))) {
                continue;
            }

            foreach (array_keys($variables) as $key) {
                $key = (string) $key;
                $source = VariableExposure::isBrowserInlined($key) ? $this->source($scope, $key) : null;

                if ($source !== null) {
                    $problems[] = new ReferenceError($scope, $key, $source, ReferenceError::SECRET_IN_PUBLIC_VALUE);
                }
            }
        }

        return $problems;
    }

    /**
     * A depth-first search over everything $scope.$key reaches, in the
     * order of each value's references, without a depth limit: the
     * resolver follows chains of any length, so the taint must too (a cap
     * would mark a long chain to a secret clean). The first secret found is
     * the answer. A search that finds none has seen every key it can reach,
     * so all of them are clean and are remembered as such; a tainted answer
     * is remembered only for $scope.$key. Missing references and cycles are
     * the resolver's errors and never resolve; they add nothing.
     */
    private function visit(string $scope, string $key): ?string
    {
        $id = $scope."\0".$key;

        if (array_key_exists($id, $this->memo)) {
            return $this->memo[$id];
        }

        $seen = [];
        $stack = [[$scope, $key]];

        while ($stack !== []) {
            [$s, $k] = array_pop($stack);
            $node = $s."\0".$k;
            $entry = $this->scopes[$s][$k] ?? null;

            if ($entry === null || isset($seen[$node])) {
                continue;
            }

            $seen[$node] = true;
            $known = array_key_exists($node, $this->memo) ? $this->memo[$node] : false;

            if ($known === null) {
                continue;
            }

            if ($entry['secret'] || is_string($known)) {
                return $this->memo[$id] = is_string($known) ? $known : "{$s}.{$k}";
            }

            foreach (array_reverse($entry['references']) as $reference) {
                $stack[] = $this->target($s, $reference);
            }
        }

        foreach (array_keys($seen) as $node) {
            $this->memo[$node] = null;
        }

        return $this->memo[$id] = null;
    }

    /**
     * @return array{string, string} [scope, key] of a stored reference name
     */
    private function target(string $scope, string $reference): array
    {
        $dot = strpos($reference, '.');

        return $dot === false ? [$scope, $reference] : [substr($reference, 0, $dot), substr($reference, $dot + 1)];
    }
}
