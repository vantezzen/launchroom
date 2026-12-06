<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintNote;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\BlueprintNoteKind;
use App\Services\Templates\TemplateCatalog;
use App\Support\Compose\ComposeYaml;
use App\Support\Templates\TeamTemplateCheck;
use App\Support\Templates\TeamTemplateCheckResult;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateDiff;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/*
| A team's own templates (D136): the same strict compiler as launchroom's
| templates; nothing a built-in can't do gets through, and every problem
| names its line.
*/

const CUSTOM_TPL = <<<'YAML'
schema: launchroom.template/v1
id: guestbook
name: Guestbook
tagline: Lets visitors leave a note.
description: A small guestbook with a Postgres database.
category: content
logo: app
inputs:
  - {id: domain, label: Domain, type: domain, optional: true}
services:
  web:
    image: ghcr.io/example/guestbook:1.2.0
    ports: ["8080"]
    environment:
      DATABASE_URL: ${service.db.url}
      SECRET_KEY: ${generate:hex:32}
    depends_on: [db]
    x-launchroom: {name: Guestbook, domain: "${input.domain}"}
  db:
    x-launchroom: {database: {engine: postgres, version: "17"}}
YAML;

function customCheck(string $yaml, array $reserved = []): TeamTemplateCheckResult
{
    return TeamTemplateCheck::of($yaml, resolve(DatabaseEngines::class), $reserved);
}

/**
 * @return list<BlueprintNote>
 */
function refusals(TeamTemplateCheckResult $result): array
{
    return array_values(array_filter($result->notes, static fn (BlueprintNote $note): bool => $note->kind === BlueprintNoteKind::Refused));
}

function withService(string $extra): string
{
    return str_replace("    x-launchroom: {name: Guestbook, domain: \"\${input.domain}\"}\n", "    x-launchroom: {name: Guestbook, domain: \"\${input.domain}\"}\n{$extra}", CUSTOM_TPL);
}

test('a template in the built-in format passes, with any registry and no digest required', function (): void {
    $result = customCheck(CUSTOM_TPL);

    expect($result->passes())->toBeTrue()
        ->and($result->slug)->toBe('guestbook')
        ->and($result->images)->toHaveCount(1)
        ->and($result->images[0]->service)->toBe('Guestbook')
        ->and($result->images[0]->pinned)->toBeFalse()
        ->and(refusals($result))->toBe([]);

    // An image without a digest is advice, with its line.
    $warning = collect($result->notes)->firstWhere('kind', BlueprintNoteKind::Warning);
    expect($warning->message)->toContain('isn’t pinned by digest')
        ->and($warning->line)->toBe(12);
});

test('host access and anything a built-in template could not do is refused with its line', function (string $extra, string $words): void {
    $result = customCheck(withService($extra));

    expect($result->passes())->toBeFalse();
    $refused = refusals($result);
    expect($refused)->not->toBe([])
        ->and(collect($refused)->pluck('message')->implode(' '))->toContain($words)
        ->and(collect($refused)->first()->line)->toBeGreaterThan(17);
})->with([
    'privileged' => ["    privileged: true\n", 'privileged'],
    'host network' => ["    network_mode: host\n", 'network_mode'],
    'the Docker socket' => ["    volumes: [\"/var/run/docker.sock:/var/run/docker.sock\"]\n", 'socket'],
    'a server folder' => ["    volumes: [\"/srv/data:/data\"]\n", '/srv/data'],
    'extra capabilities' => ["    cap_add: [SYS_ADMIN]\n", 'SYS_ADMIN'],
    'devices' => ["    devices: [\"/dev/fuse:/dev/fuse\"]\n", 'devices'],
    'an ignored key' => ["    restart: always\n", 'restart'],
    'a shell string' => ["    command: \"npm start && echo done\"\n", 'list'],
]);

test('unknown top-level keys, a missing field and an unknown category name their lines', function (): void {
    $yaml = str_replace(['category: content', 'tagline: Lets visitors leave a note.'], ['category: games', 'include: https://example.com/more.yaml'], CUSTOM_TPL);
    $result = customCheck($yaml);
    $messages = collect(refusals($result));

    expect($result->passes())->toBeFalse()
        ->and($messages->firstWhere('field', 'include')?->line)->toBe(4)
        ->and($messages->firstWhere('field', 'category')?->line)->toBe(6)
        ->and($messages->pluck('message')->implode(' '))->toContain('tagline must be text');
});

test('expressions must be ones launchroom knows', function (): void {
    $result = customCheck(str_replace('${generate:hex:32}', '${generate:shell:rm}', CUSTOM_TPL));

    expect($result->passes())->toBeFalse()
        ->and(collect(refusals($result))->pluck('message')->implode(' '))->toContain('isn’t a template expression');
});

test('the id is a slug and never one of launchroom’s own templates', function (): void {
    $bad = customCheck(str_replace('id: guestbook', 'id: My Guestbook', CUSTOM_TPL));
    expect($bad->passes())->toBeFalse()
        ->and(refusals($bad)[0]->message)->toStartWith('id must be a slug')
        ->and(refusals($bad)[0]->line)->toBe(2);

    $reserved = customCheck(str_replace('id: guestbook', 'id: umami', CUSTOM_TPL), resolve(TemplateCatalog::class)->builtInIds());
    expect($reserved->passes())->toBeFalse()
        ->and(refusals($reserved)[0]->message)->toContain('one of launchroom’s templates');
});

test('oversized files, YAML bombs and deep nesting are refused before anything is compiled', function (): void {
    expect(customCheck(CUSTOM_TPL.'#'.str_repeat('x', TeamTemplateCheck::MAX_BYTES))->notes[0]->message)->toContain('larger than 128 KB');

    $bomb = "a: &a [x, x, x, x, x, x, x, x, x, x]\n";

    foreach (range(1, 8) as $level) {
        $bomb .= 'l'.$level.': &l'.$level.' ['.implode(', ', array_fill(0, 10, $level === 1 ? '*a' : '*l'.($level - 1))).']'."\n";
    }

    expect(customCheck($bomb)->passes())->toBeFalse()
        ->and(customCheck($bomb)->notes[0]->message)->toMatch('/aliases|expands/');

    $deep = 'a:'.str_repeat("\n".'  ', 1).implode('', array_map(static fn (int $i): string => str_repeat('  ', $i).'k'.$i.":\n", range(1, 40)));
    expect(customCheck($deep)->passes())->toBeFalse();

    expect(customCheck("schema: !php/object 'O:8:\"stdClass\":0:{}'\n")->passes())->toBeFalse()
        ->and(customCheck('')->notes[0]->message)->toBe('The file is empty.');
});

test('the compiler keeps the curated image rule for launchroom’s own templates', function (): void {
    $definition = TemplateCompiler::parse(CUSTOM_TPL, 'guestbook');
    $engines = resolve(DatabaseEngines::class);

    expect(implode(' ', TemplateCompiler::lint($definition, $engines)))->toContain('pinned by digest')
        ->and(TemplateCompiler::lint($definition, $engines, curated: false))->toBe([]);
});

test('every built-in template also passes as a team template', function (): void {
    $catalog = resolve(TemplateCatalog::class);

    foreach ($catalog->paths() as $id => $path) {
        $result = customCheck((string) file_get_contents($path));

        expect($result->passes())->toBeTrue("{$id}: ".implode(' ', array_map(static fn (BlueprintNote $note): string => $note->message, refusals($result))));
    }
});

test('the diff lists what an update changes', function (): void {
    $old = TemplateCompiler::parse(CUSTOM_TPL, 'guestbook');
    $new = TemplateCompiler::parse(str_replace(
        ['guestbook:1.2.0', 'name: Guestbook', '      SECRET_KEY: ${generate:hex:32}'],
        ['guestbook:1.3.0', 'name: Guest book', "      SECRET_KEY: \${generate:hex:32}\n      SMTP_HOST: smtp.example.com"],
        CUSTOM_TPL,
    )."\n  cache:\n    x-launchroom: {database: {engine: redis, version: \"8\"}}\n", 'guestbook');

    $changes = collect(TemplateDiff::between($old, $new))->map(static fn ($change): string => "{$change->kind} {$change->subject}".($change->detail === null ? '' : ": {$change->detail}"));

    expect($changes->all())->toContain('changed Name: Guestbook → Guest book')
        ->toContain('changed Image of web: ghcr.io/example/guestbook:1.2.0 → ghcr.io/example/guestbook:1.3.0')
        ->toContain('added Variable SMTP_HOST of web')
        ->toContain('added Service cache: managed redis 8');
});

test('the public JSON Schema accepts every built-in template and refuses what the compiler refuses', function (): void {
    $validator = new Validator;
    $path = resource_path('schema/launchroom.template.v1.json');
    $validator->resolver()?->registerFile('https://launchroom.vantezzen.io/schema/launchroom.template.v1.json', $path);
    $schema = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $asJson = static fn (string $yaml): mixed => json_decode((string) json_encode(ComposeYaml::parse($yaml)));

    foreach (resolve(TemplateCatalog::class)->paths() as $id => $file) {
        $result = $validator->validate($asJson((string) file_get_contents($file)), 'https://launchroom.vantezzen.io/schema/launchroom.template.v1.json');
        $error = $result->error();
        expect($result->isValid())->toBeTrue($id.': '.($error instanceof ValidationError ? json_encode((new ErrorFormatter)->format($error)) : ''));
    }

    expect($validator->validate($asJson(withService("    privileged: true\n")), 'https://launchroom.vantezzen.io/schema/launchroom.template.v1.json')->isValid())->toBeFalse()
        ->and($schema['properties']['category']['enum'])->toBe(array_keys(TemplateCompiler::CATEGORIES))
        ->and($schema['$defs']['input']['properties']['type']['enum'])->toBe(TemplateCompiler::INPUT_TYPES);
});
