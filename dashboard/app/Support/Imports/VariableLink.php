<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\SourceVariableReference;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\ReferencePart;

/**
 * What the planner learned about one variable (docs/25 §3.3): which source
 * item it reads and how, so the translation can turn it into a launchroom
 * reference once both ends have their blueprint keys. Holds a parsed URL
 * with source values: never serialized or printed.
 */
final readonly class VariableLink
{
    /**
     * @param  list<SourceVariableReference>  $references
     */
    private function __construct(
        public string $form,
        public ?string $target,
        public ?LinkKind $kind = null,
        public ?ReferencePart $part = null,
        public ?string $database = null,
        public ?ConnectionString $url = null,
        public array $references = [],
        public bool $withPort = false,
        /** TEMPLATE: vault ref of the unrendered text. */
        public ?string $template = null,
    ) {}

    /** The value is the source's own template with placeholders. */
    public const string TEMPLATE = 'template';

    /** The value is a connection URL to `target`. */
    public const string URL = 'url';

    /** The value is one part (host, port, user, …) of a connection to `target`. */
    public const string PART = 'part';

    /**
     * @param  list<SourceVariableReference>  $references
     */
    public static function template(string $template, array $references): self
    {
        return new self(self::TEMPLATE, null, LinkKind::Explicit, references: $references, template: $template);
    }

    public static function url(string $target, LinkKind $kind, ConnectionString $url): self
    {
        return new self(self::URL, $target, $kind, database: $url->database(), url: $url);
    }

    public static function part(string $target, ReferencePart $part, ?string $database = null, bool $withPort = false, LinkKind $kind = LinkKind::Hostname): self
    {
        return new self(self::PART, $target, $kind, $part, $database, withPort: $withPort);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['form' => $this->form, 'target' => $this->target, 'part' => $this->part, 'database' => $this->database];
    }
}
