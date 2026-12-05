<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers;

use App\Enums\Imports\ImportSourceKind;
use Illuminate\Container\Attributes\Tag;
use InvalidArgumentException;

/**
 * The readers launchroom has, by source kind (docs/25 §2.2). Readers are
 * registered with the `import.readers` container tag
 * (App\Providers\ImportsServiceProvider::READERS); a kind without one is
 * shown as not available yet.
 */
final readonly class SourceReaderRegistry
{
    public const string TAG = 'import.readers';

    /** @var array<string, SourceReader> */
    private array $readers;

    /**
     * @param  iterable<SourceReader>  $readers
     */
    public function __construct(#[Tag(self::TAG)] iterable $readers)
    {
        $byKind = [];

        foreach ($readers as $reader) {
            $byKind[$reader->kind()->value] = $reader;
        }

        $this->readers = $byKind;
    }

    public function supports(ImportSourceKind $kind): bool
    {
        return isset($this->readers[$kind->value]);
    }

    /**
     * @throws InvalidArgumentException when the kind has no reader
     */
    public function for(ImportSourceKind $kind): SourceReader
    {
        return $this->readers[$kind->value] ?? throw new InvalidArgumentException("No reader for {$kind->value}.");
    }

    /**
     * The kinds that have a reader, in the enum's order.
     *
     * @return list<ImportSourceKind>
     */
    public function kinds(): array
    {
        return array_values(array_filter(ImportSourceKind::cases(), $this->supports(...)));
    }
}
