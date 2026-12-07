<?php

declare(strict_types=1);

namespace App\Support\Imports\ConfigFiles;

use JsonException;

/**
 * A CapRover `captain-definition` (https://caprover.com/docs/deployments/captain-definition):
 * how CapRover builds an app from its repository. Schema version 2 names
 * one of `dockerfilePath` (a Dockerfile, relative to the definition's
 * folder, which is also the build context), `dockerfileLines` (an inline Dockerfile), `imageName` (an
 * image to run) or `templateId` (a Dockerfile CapRover generates, like
 * `node/18`). Pure; ≤ 64 KiB, nesting ≤ 32.
 */
final readonly class CaptainDefinition
{
    public const string FILE = 'captain-definition';

    public const int MAX_BYTES = 65536;

    public function __construct(
        /** The Dockerfile relative to the definition's folder, the build context (`docker/Dockerfile`). */
        public ?string $dockerfile = null,
        /** The definition carries its Dockerfile inline. */
        public bool $inlineDockerfile = false,
        public ?string $imageName = null,
        public ?string $templateId = null,
    ) {}

    /**
     * @throws ConfigFileInvalid
     */
    public static function parse(string $text): self
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw ConfigFileInvalid::tooLarge(self::FILE, self::MAX_BYTES);
        }

        try {
            $json = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ConfigFileInvalid::syntax(self::FILE);
        }

        if (! is_array($json) || array_is_list($json) || ! in_array($json['schemaVersion'] ?? null, [2, '2'], true)) {
            throw new ConfigFileInvalid('captain-definition isn’t schema version 2, so launchroom doesn’t read it.');
        }

        $string = static fn (string $key): ?string => is_string($json[$key] ?? null) && trim($json[$key]) !== '' ? trim($json[$key]) : null;
        $path = $string('dockerfilePath');

        return new self(
            dockerfile: $path === null ? null : self::normalize($path),
            inlineDockerfile: is_array($json['dockerfileLines'] ?? null) && $json['dockerfileLines'] !== [],
            imageName: $string('imageName'),
            templateId: $string('templateId'),
        );
    }

    /**
     * `./docker/Dockerfile` → `docker/Dockerfile`; a path that leaves the
     * build context is dropped (null), as CapRover refuses it too.
     */
    private static function normalize(string $path): ?string
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }

                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return $parts === [] ? null : implode('/', $parts);
    }
}
