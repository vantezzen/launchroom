<?php

declare(strict_types=1);

namespace App\Data\Templates;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * One difference between a URL template as stored and the file at its
 * address now (D136, "Check for updates").
 */
final class TemplateChangeData extends Data
{
    public function __construct(
        #[LiteralTypeScriptType("'added' | 'removed' | 'changed'")]
        public string $kind,
        /** What changed: "Service worker", "Name", "Variable SMTP_HOST of web". */
        public string $subject,
        /** Before and after when they fit on a line: "postgres:16 → postgres:17". */
        public ?string $detail = null,
    ) {}
}
