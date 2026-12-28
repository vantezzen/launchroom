<?php

declare(strict_types=1);

namespace App\Support\Templates;

use App\Data\Blueprints\BlueprintNote;
use App\Data\Templates\TemplateImageData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\BlueprintNoteKind;
use App\Support\Compose\ComposeRejected;
use App\Support\Compose\ComposeYaml;
use App\Support\Compose\YamlLineIndex;
use App\Support\Images\ImageReference;
use App\Support\Slug;

/**
 * Checks a team's own template (D136, docs/17 §3.6) with exactly the rules
 * of launchroom's templates: the same parser (size, alias, node and depth
 * limits), the same compiler and the Compose translator in strict mode, so
 * the file is accepted only when every line is something launchroom runs.
 * The one difference is the curated catalog's image rule: a team's template
 * runs the images its author pins. Pure: no I/O.
 *
 * Every problem becomes a refused note with its line where one can be
 * found; advice that doesn't block (an image without a digest) is a warning.
 */
final class TeamTemplateCheck
{
    /** Size of one template file (launchroom's largest, Supabase, is about 35 KiB). */
    public const int MAX_BYTES = 131072;

    /**
     * @param  list<string>  $reserved  ids of launchroom's own templates
     */
    public static function of(string $yaml, DatabaseEngines $engines, array $reserved = []): TeamTemplateCheckResult
    {
        if (strlen($yaml) > self::MAX_BYTES) {
            return self::refused('The file is larger than '.intdiv(self::MAX_BYTES, 1024).' KB.');
        }

        if (trim($yaml) === '') {
            return self::refused('The file is empty.');
        }

        if (! mb_check_encoding($yaml, 'UTF-8') || str_contains($yaml, "\0")) {
            return self::refused('The file must be UTF-8 text.');
        }

        try {
            $data = ComposeYaml::parse($yaml);
        } catch (ComposeRejected $e) {
            return self::refused($e->getMessage(), $e->yamlLine);
        }

        $lines = YamlLineIndex::of($yaml);
        $slug = is_string($data['id'] ?? null) ? $data['id'] : null;
        $notes = [];

        if ($slug === null || ! Slug::isValid($slug)) {
            $notes[] = self::note('id must be a slug: lowercase letters, digits and dashes, like my-app.', 'id', $lines);
            $slug = null;
        } elseif (in_array($slug, $reserved, true)) {
            $notes[] = self::note("“{$slug}” is the id of one of launchroom’s templates. Choose another id.", 'id', $lines);
        }

        try {
            $template = TemplateCompiler::parse($yaml, $slug ?? '');
        } catch (TemplateInvalid $e) {
            foreach ($e->problems as $problem) {
                // The id has its own note above.
                if ($slug === null && str_starts_with($problem, 'id must be')) {
                    continue;
                }

                $notes[] = self::fromProblem($problem, $lines, $data);
            }

            return new TeamTemplateCheckResult(null, $notes, [], $slug);
        }

        foreach (TemplateCompiler::lint($template, $engines, curated: false) as $problem) {
            $notes[] = self::fromProblem($problem, $lines, $data);
        }

        $images = self::images($template);

        foreach ($images as $key => $image) {
            if (! $image->pinned) {
                $notes[] = new BlueprintNote(
                    BlueprintNoteKind::Warning,
                    "{$key}: {$image->image} isn’t pinned by digest. Add @sha256:… so every project gets the same build.",
                    "services.{$key}.image",
                    $lines->line("services.{$key}.image"),
                );
            }
        }

        if ($template->repositories !== []) {
            $notes[] = new BlueprintNote(BlueprintNoteKind::Ignored, 'repositories is only used by launchroom’s own templates.', 'repositories', $lines->line('repositories'));
        }

        $blocking = array_any($notes, static fn (BlueprintNote $note): bool => $note->kind === BlueprintNoteKind::Refused);

        return new TeamTemplateCheckResult($blocking ? null : $template, $notes, array_values($images), $slug);
    }

    /**
     * The images the template runs, by service key.
     *
     * @return array<string, TemplateImageData>
     */
    public static function images(TemplateDefinition $template): array
    {
        $images = [];

        foreach ($template->services as $key => $service) {
            if (! is_array($service) || ! is_string($service['image'] ?? null)) {
                continue;
            }

            $extension = is_array($service['x-launchroom'] ?? null) ? $service['x-launchroom'] : [];
            $name = is_string($extension['name'] ?? null) && trim($extension['name']) !== '' ? trim($extension['name']) : (string) $key;
            $reference = ImageReference::tryParse($service['image']);
            $images[(string) $key] = new TemplateImageData($name, $service['image'], $reference instanceof ImageReference && $reference->digest !== null);
        }

        return $images;
    }

    private static function refused(string $message, ?int $line = null): TeamTemplateCheckResult
    {
        return new TeamTemplateCheckResult(null, [new BlueprintNote(BlueprintNoteKind::Refused, $message, null, $line)], [], null);
    }

    private static function note(string $message, string $field, YamlLineIndex $lines): BlueprintNote
    {
        return new BlueprintNote(BlueprintNoteKind::Refused, $message, $field, $lines->line($field));
    }

    /**
     * A compiler or translator problem as a note with its line: the
     * translator says "line 14: …" or "web (line 14): …", the compiler
     * names the field ("inputs.2 needs …", "web: …", "Unknown key “x”").
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function fromProblem(string $problem, YamlLineIndex $lines, array $data): BlueprintNote
    {
        if (preg_match('/^line (\d+): (.+)$/s', $problem, $m) === 1) {
            return new BlueprintNote(BlueprintNoteKind::Refused, $m[2], null, (int) $m[1]);
        }

        if (preg_match('/^([a-z0-9-]+) \(line (\d+)\): (.+)$/s', $problem, $m) === 1) {
            return new BlueprintNote(BlueprintNoteKind::Refused, "{$m[1]}: {$m[3]}", "services.{$m[1]}", (int) $m[2]);
        }

        $services = is_array($data['services'] ?? null) ? $data['services'] : [];
        $field = match (true) {
            preg_match('/^([a-z0-9-]+): /', $problem, $m) === 1 && array_key_exists($m[1], $services) => "services.{$m[1]}",
            preg_match('/^The service name ([^ ]+) /', $problem, $m) === 1 => "services.{$m[1]}",
            preg_match('/^((?:inputs|notes|repositories)\.\d+)\b/', $problem, $m) === 1 => $m[1],
            preg_match('/^Unknown key “([^”]+)”/u', $problem, $m) === 1 => $m[1],
            preg_match('/^Unknown category/', $problem) === 1 => 'category',
            preg_match('/^The logo /', $problem) === 1 => 'logo',
            preg_match('/^The input ([A-Za-z0-9_]+) /', $problem, $m) === 1 => self::inputPath($data, $m[1]),
            preg_match('/^(schema|id|name|tagline|description|category|logo|website|license|starter|signIn|firstStep|services|configs|repositories|inputs|notes) /', $problem, $m) === 1 => $m[1],
            default => null,
        };

        return new BlueprintNote(BlueprintNoteKind::Refused, $problem, $field, $field === null ? null : $lines->line($field));
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function inputPath(array $data, string $id): string
    {
        foreach (is_array($data['inputs'] ?? null) ? $data['inputs'] : [] as $index => $input) {
            if (is_array($input) && ($input['id'] ?? null) === $id) {
                return "inputs.{$index}";
            }
        }

        return 'inputs';
    }
}
