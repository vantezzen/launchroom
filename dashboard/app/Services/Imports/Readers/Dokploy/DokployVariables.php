<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Dokploy;

use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Enums\Imports\ReferencePart;
use App\Enums\VariableType;
use App\Support\Imports\SealedValues;
use App\Support\Variables\EnvFileParser;
use SensitiveParameter;

/**
 * Dokploy's variables: `.env` text on projects, environments and services,
 * with references resolved at deploy time (docs/notes/2026-12-imports/03
 * §1.2): `${{project.KEY}}` and `${{environment.KEY}}` read the shared
 * variables, `${{KEY}}` another variable of the same service and
 * `${{vault.…}}` an external secret store launchroom can't read.
 *
 * Every value goes into the vault as it is parsed; a referencing variable
 * keeps its text as `template` and its value rendered the way Dokploy
 * would render it.
 */
final readonly class DokployVariables
{
    private const string PLACEHOLDER = '/\$\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/';

    /**
     * @param  array<string, string>  $shared  shared key => value (project and environment merged)
     */
    public function __construct(
        private SealedValues $values,
        #[SensitiveParameter] private array $shared = [],
    ) {}

    /**
     * `KEY=value` lines as plain key => value, for the shared scopes.
     *
     * @return array<string, string>
     */
    public static function parse(#[SensitiveParameter] ?string $env): array
    {
        $pairs = [];

        foreach (EnvFileParser::parse((string) $env)->entries as $entry) {
            $pairs[$entry->key] = $entry->value;
        }

        return $pairs;
    }

    /**
     * The shared variables of an environment as source variables (plain values).
     *
     * @return list<SourceVariable>
     */
    public function shared(): array
    {
        $list = [];

        foreach ($this->shared as $key => $value) {
            $list[] = new SourceVariable(key: $key, value: $this->values->seal($value), secret: VariableType::suggestFor($key) === VariableType::Secret);
        }

        return $list;
    }

    /**
     * A service's `.env` text as source variables.
     *
     * @param  list<string>  $warnings  gets one sentence per value launchroom can't read
     * @return list<SourceVariable>
     */
    public function service(#[SensitiveParameter] ?string $env, string $serviceName, array &$warnings, bool $secret = false): array
    {
        $own = [];
        $types = [];

        foreach (EnvFileParser::parse((string) $env)->entries as $entry) {
            $own[$entry->key] = $entry->value;
            $types[$entry->key] = $entry->suggestedType;
        }

        $list = [];

        foreach ($own as $key => $raw) {
            $isSecret = $secret || $types[$key] === VariableType::Secret;

            if (preg_match_all(self::PLACEHOLDER, $raw, $matches, PREG_SET_ORDER) === 0) {
                $list[] = new SourceVariable(key: $key, value: $this->values->seal($raw), secret: $isSecret);

                continue;
            }

            $references = [];
            $rendered = $raw;
            $readable = true;

            foreach ($matches as [$placeholder, $name]) {
                $dot = strpos($name, '.');
                [$scope, $target] = $dot === false ? [null, $name] : [substr($name, 0, $dot), substr($name, $dot + 1)];

                if ($scope === 'project' || $scope === 'environment') {
                    $references[] = new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Value, key: $target, shared: true);
                    $rendered = str_replace($placeholder, $this->shared[$target] ?? '', $rendered);

                    if (! isset($this->shared[$target])) {
                        $warnings[] = "{$key} of {$serviceName} reads {$scope}.{$target}, which isn’t set in Dokploy.";
                    }
                } elseif ($scope === null) {
                    $references[] = new SourceVariableReference(placeholder: $placeholder, part: ReferencePart::Value, key: $target);
                    $rendered = str_replace($placeholder, $own[$target] ?? '', $rendered);
                } else {
                    // vault.* and other stores resolve only inside Dokploy.
                    $readable = false;
                    $warnings[] = "{$key} of {$serviceName} comes from an external secret store Dokploy reads at deploy time, so launchroom asks for its value.";
                }
            }

            $list[] = $readable
                ? new SourceVariable(key: $key, value: $this->values->seal($rendered), secret: $isSecret, template: $this->values->seal($raw), references: $references)
                : new SourceVariable(key: $key, readable: false, secret: true);
        }

        return $list;
    }
}
