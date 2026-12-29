<?php

declare(strict_types=1);

namespace App\Support\Templates;

use App\Data\Templates\TemplateChangeData;
use App\Data\Templates\TemplateInputData;

/**
 * What changes between two versions of a team's template (D136, "Check for
 * updates"): the details people see on the sheet, services added and
 * removed, a new image, variables, ports and the rest of a service's
 * settings. Pure; generated values are expressions, so nothing secret is
 * ever in a template to compare.
 */
final class TemplateDiff
{
    private const array FIELDS = [
        'name' => 'Name',
        'tagline' => 'Tagline',
        'description' => 'Description',
        'category' => 'Category',
        'logo' => 'Logo',
        'website' => 'Website',
        'license' => 'License',
    ];

    /**
     * @return list<TemplateChangeData>
     */
    public static function between(TemplateDefinition $old, TemplateDefinition $new): array
    {
        $changes = [];

        foreach (self::FIELDS as $field => $label) {
            $before = $old->{$field};
            $after = $new->{$field};

            if ($before !== $after) {
                $changes[] = new TemplateChangeData('changed', $label, self::short($before, $after));
            }
        }

        if ($old->notes !== $new->notes) {
            $changes[] = new TemplateChangeData('changed', 'Notes');
        }

        if ($old->signIn?->toArray() !== $new->signIn?->toArray()) {
            $changes[] = new TemplateChangeData('changed', 'First sign-in');
        }

        if ($old->firstStep?->toArray() !== $new->firstStep?->toArray()) {
            $changes[] = new TemplateChangeData('changed', 'First step after going live');
        }

        $oldInputs = array_column(array_map(static fn (TemplateInputData $input): array => $input->toArray(), $old->inputs), null, 'id');
        $newInputs = array_column(array_map(static fn (TemplateInputData $input): array => $input->toArray(), $new->inputs), null, 'id');

        foreach (array_diff_key($newInputs, $oldInputs) as $id => $input) {
            $changes[] = new TemplateChangeData('added', 'Input '.self::text($input['label'] ?? $id));
        }

        foreach (array_diff_key($oldInputs, $newInputs) as $id => $input) {
            $changes[] = new TemplateChangeData('removed', 'Input '.self::text($input['label'] ?? $id));
        }

        foreach (array_intersect_key($newInputs, $oldInputs) as $id => $input) {
            if ($input !== $oldInputs[$id]) {
                $changes[] = new TemplateChangeData('changed', 'Input '.self::text($input['label'] ?? $id));
            }
        }

        foreach ($new->services as $key => $service) {
            $key = (string) $key;

            if (! array_key_exists($key, $old->services)) {
                $changes[] = new TemplateChangeData('added', "Service {$key}", self::source($service));

                continue;
            }

            $changes = [...$changes, ...self::service($key, $old->services[$key], $service)];
        }

        foreach ($old->services as $key => $service) {
            if (! array_key_exists($key, $new->services)) {
                $changes[] = new TemplateChangeData('removed', 'Service '.$key, self::source($service));
            }
        }

        if ($old->configs !== $new->configs) {
            $changes[] = new TemplateChangeData('changed', 'Config files');
        }

        return $changes;
    }

    /**
     * @return list<TemplateChangeData>
     */
    private static function service(string $key, mixed $old, mixed $new): array
    {
        $old = is_array($old) ? $old : [];
        $new = is_array($new) ? $new : [];
        $changes = [];

        if (($old['image'] ?? null) !== ($new['image'] ?? null)) {
            $changes[] = new TemplateChangeData('changed', "Image of {$key}", self::short(self::source($old), self::source($new)));
        }

        $oldEnv = self::environment($old['environment'] ?? []);
        $newEnv = self::environment($new['environment'] ?? []);

        foreach (array_diff_key($newEnv, $oldEnv) as $variable => $_) {
            $changes[] = new TemplateChangeData('added', "Variable {$variable} of {$key}");
        }

        foreach (array_diff_key($oldEnv, $newEnv) as $variable => $_) {
            $changes[] = new TemplateChangeData('removed', "Variable {$variable} of {$key}");
        }

        foreach (array_intersect_key($newEnv, $oldEnv) as $variable => $value) {
            if ($value !== $oldEnv[$variable]) {
                $changes[] = new TemplateChangeData('changed', "Variable {$variable} of {$key}");
            }
        }

        // Firewall exceptions (D137) are named on their own: they turn rules off.
        $oldFirewall = self::firewall($old);
        $newFirewall = self::firewall($new);

        if ($oldFirewall !== $newFirewall) {
            $changes[] = new TemplateChangeData(
                $oldFirewall === null ? 'added' : ($newFirewall === null ? 'removed' : 'changed'),
                "Firewall exceptions of {$key}",
                $oldFirewall === null || $newFirewall === null ? ($newFirewall ?? $oldFirewall) : self::short($oldFirewall, $newFirewall),
            );
        }

        $rest = static function (array $service): array {
            $service = array_diff_key($service, ['image' => true, 'environment' => true]);

            if (is_array($service['x-launchroom'] ?? null)) {
                unset($service['x-launchroom']['firewall']);
            }

            return $service;
        };

        if ($rest($old) != $rest($new)) {
            $fields = array_keys(array_filter(
                array_replace(array_fill_keys(array_keys($rest($old)), true), array_fill_keys(array_keys($rest($new)), true)),
                static fn (bool $_, string $field): bool => ($old[$field] ?? null) != ($new[$field] ?? null),
                ARRAY_FILTER_USE_BOTH,
            ));
            $changes[] = new TemplateChangeData('changed', "Settings of {$key}", implode(', ', array_map(static fn (string $field): string => $field === 'x-launchroom' ? 'launchroom settings' : $field, $fields)));
        }

        return $changes;
    }

    /**
     * `x-launchroom.firewall.exceptions` as a short text ("911100, 920340
     * under /remote.php/"), null without any.
     *
     * @param  array<array-key, mixed>  $service
     */
    private static function firewall(array $service): ?string
    {
        $entries = is_array($service['x-launchroom'] ?? null) && is_array($service['x-launchroom']['firewall'] ?? null) && is_array($service['x-launchroom']['firewall']['exceptions'] ?? null)
            ? $service['x-launchroom']['firewall']['exceptions']
            : [];
        $parts = [];

        foreach ($entries as $entry) {
            $rules = is_array($entry) && is_array($entry['rules'] ?? null) ? $entry['rules'] : [];
            $path = is_array($entry) ? self::text($entry['path'] ?? '') : '';
            $parts[] = is_array($entry) && ($entry['body'] ?? null) === true
                ? 'content of '.$path
                : implode(', ', array_map(self::text(...), $rules)).' under '.$path;
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    /**
     * Compose `environment` as a map, list (`KEY=value`) or nothing.
     *
     * @return array<string, string>
     */
    private static function environment(mixed $environment): array
    {
        if (! is_array($environment)) {
            return [];
        }

        $map = [];

        foreach ($environment as $key => $value) {
            if (is_int($key) && is_string($value)) {
                [$name, $rest] = array_pad(explode('=', $value, 2), 2, '');
                $map[$name] = $rest;
            } else {
                $map[(string) $key] = is_scalar($value) ? (string) $value : (string) json_encode($value);
            }
        }

        return $map;
    }

    private static function source(mixed $service): string
    {
        if (! is_array($service)) {
            return '';
        }

        if (is_string($service['image'] ?? null)) {
            return (string) preg_replace('/@sha256:([0-9a-f]{12})[0-9a-f]{52}$/', '@sha256:$1…', $service['image']);
        }

        $database = is_array($service['x-launchroom'] ?? null) && is_array($service['x-launchroom']['database'] ?? null) ? $service['x-launchroom']['database'] : null;

        return $database === null ? '' : 'managed '.self::text($database['engine'] ?? '').' '.self::text($database['version'] ?? '');
    }

    private static function short(mixed $before, mixed $after): ?string
    {
        $before = self::text($before);
        $after = self::text($after);

        return mb_strlen($before) + mb_strlen($after) <= 140 ? ($before === '' ? 'none' : $before).' → '.($after === '' ? 'none' : $after) : null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
