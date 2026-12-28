<?php

declare(strict_types=1);

use App\Data\External\ExternalPresetOptionData;
use App\Data\Services\ExternalKey;
use App\Data\Services\ExternalSource;
use App\Enums\DatabaseEngine;
use App\Enums\External\ExternalPresetKind;
use App\Support\External\ExternalCatalog;
use App\Support\External\ExternalPresetInvalid;
use App\Support\External\ExternalPresetVariables;

/*
| D162: presets are data files. Every file passes the JSON Schema and the
| catalog's own rules; shipped ids never go away (services store them).
*/

test('every preset file passes the schema and the catalog rules', function (): void {
    $problems = ExternalCatalog::lint();

    expect(count($problems))->toBeGreaterThanOrEqual(40)
        ->and(array_filter($problems))->toBe([]);
});

test('every file parses into the catalog', function (): void {
    expect(ExternalCatalog::ids())->toHaveCount(count(ExternalCatalog::paths()));
});

test('the D159 presets keep their ids, and the config file schema lists every preset', function (): void {
    expect(ExternalCatalog::ids())->toContain('postmark', 'resend', 'ses', 'smtp', 'postgres', 'mysql', 'mongodb', 'redis', 'values');

    $schema = json_decode((string) file_get_contents(resource_path('schema/launchroom.v1.json')), true, 512, JSON_THROW_ON_ERROR);
    $find = static function (array $node) use (&$find): ?array {
        if (isset($node['properties']['preset']['enum']) && in_array('postmark', $node['properties']['preset']['enum'], true)) {
            return $node['properties']['preset']['enum'];
        }

        foreach ($node as $child) {
            if (is_array($child) && ($found = $find($child)) !== null) {
                return $found;
            }
        }

        return null;
    };
    $enum = $find($schema);
    sort($enum);
    $ids = ExternalCatalog::ids();
    sort($ids);

    expect($enum)->toBe($ids);
});

test('checks call fixed https hosts only, with values in headers', function (): void {
    foreach (ExternalCatalog::all() as $preset) {
        $check = $preset->check;

        if ($check === null || $check->builtin !== null) {
            continue;
        }

        expect($check->url)->toStartWith('https://')
            ->and($check->url)->not->toContain('{')
            ->and($check->outcomes)->not->toBeEmpty();
    }
});

test('the catalog rules refuse a check URL with a variable and a signal on an unknown name', function (): void {
    $yaml = <<<'YAML'
        schema: launchroom.external-service/v1
        id: bad
        name: Bad
        category: other
        logo: bad
        service_name: bad
        kind: api
        docs: https://example.com
        variables:
          - {key: BAD_KEY, label: Key}
        check:
          url: https://api.example.com/{BAD_KEY}
          outcomes:
            - {status: [200], result: passed, message: "ok"}
        detect:
          keys: [OTHER_KEY]
        YAML;
    $preset = ExternalCatalog::parse($yaml, 'bad');
    $rules = new ReflectionMethod(ExternalCatalog::class, 'rules')->invoke(null, $preset);

    expect($rules)->toContain('check.url: a fixed https URL, no variables in it.')
        ->toContain('detect.keys: OTHER_KEY isn’t a name of one of the variables.');
});

test('a file whose id isn’t its name doesn’t parse', function (): void {
    ExternalCatalog::parse("schema: launchroom.external-service/v1\nid: one\nname: X\ncategory: other\nlogo: x\nservice_name: x\nkind: values\n", 'two');
})->throws(ExternalPresetInvalid::class);

test('the Add sheet lists every preset grouped by category, generic presets last in theirs', function (): void {
    $options = ExternalPresetOptionData::options();
    $email = array_values(array_filter($options, static fn (ExternalPresetOptionData $option): bool => $option->group === 'email'));

    expect(array_map(static fn (ExternalPresetOptionData $option): string => $option->preset, $options))->toBe(ExternalCatalog::ids())
        ->and(end($email)->preset)->toBe('smtp')
        ->and($options[0]->groupLabel)->toBe('Email')
        ->and(array_find($options, static fn (ExternalPresetOptionData $o): bool => $o->preset === 'stripe')?->keywords)->toContain('STRIPE_SECRET_KEY');
});

test('every preset’s fields turn into rows and every style references them', function (string $id): void {
    $preset = ExternalCatalog::get($id);
    $source = new ExternalSource($preset->id, $preset->kind === ExternalPresetKind::Values ? [new ExternalKey('X')] : []);
    $fields = [];

    foreach (ExternalPresetVariables::fields($source) as $field) {
        $fields[$field->key] = match (true) {
            $field->choices !== [] => $field->choices[0]->value,
            $field->key === 'MAIL_FROM_ADDRESS' => 'a@example.com',
            $field->key === 'AWS_REGION' => 'eu-west-1',
            $field->key === 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE123456',
            $field->key === 'SMTP_HOST' => 'smtp.example.com',
            $field->key === 'SMTP_PORT' => '587',
            $preset->engine() instanceof DatabaseEngine => ExternalPresetVariables::schemes($preset->engine())[0].'://u:p@'.(($preset->detect->hosts[0]['suffix'] ?? null) !== null ? 'x.'.$preset->detect->hosts[0]['suffix'] : 'db.example.com').'/app',
            $preset->variable($field->key)?->pattern !== null => match ($preset->id) {
                'sentry' => 'https://abc123@o1.ingest.sentry.io/42',
                'glitchtip' => 'https://abc123@errors.example.com/1',
                'slack-webhook' => 'https://hooks.slack.com/services/T000/B000/XXXX',
                default => throw new LogicException("Give {$preset->id}.{$field->key} a sample."),
            },
            default => 'value-'.strtolower($field->key),
        };
    }

    $presets = resolve(ExternalPresetVariables::class);
    $rows = $presets->rows($source, $fields);

    foreach (ExternalPresetVariables::styles($source) as $style) {
        foreach ($presets->connectionVariables($source, $style, 'svc') as $value) {
            if (preg_match('/^\$\{\{svc\.([A-Z0-9_]+)\}\}$/', $value, $match) === 1) {
                expect($rows)->toHaveKey($match[1]);
            }
        }
    }
})->with(array_map(static fn (string $path): string => basename($path, '.yaml'), glob(__DIR__.'/../../../resources/external-services/*.yaml') ?: []));
